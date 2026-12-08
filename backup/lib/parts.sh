# shellcheck shell=bash
# shellcheck disable=SC2034   # many variables are only used in the scripts
###############################################################################
# A part that isn't there tonight (2.87) - sourced by lib/common.sh, for backup.sh and setup.sh
#
# A locked or unmounted dataset shows as an empty folder, a pool or disk that is away takes its part of a share with it:
# up to 2.86 the run backed up what was left, counted it as a good state, and the retention aged out the good ones behind
# it - every night, with the result «ok». Now such a source (share, app, VM, backup place) is held: not uploaded, not sent
# to a partner, its older states not thinned, its package left as it was; the run ends with an error that names it and
# why. Everything else goes on. Once the part is back, the next run goes on by itself.
#
# How the engine knows that a part was there: state/parts.json, written by every real run on this server -
#   {v: 1, run, time, sign: {flash, hw},
#    shares: {<share>: {on: {<pool or disk>: {n: <entries at its top>, g: <guid of its dataset, ''>}}}},
#    paths: {"<share>/<folder>": [<pool or disk>…]},              the folders of apps, VMs and the backup place
#    ds: {<guid>: {name, share, rel}},                            the datasets that were mounted in the shares
#    accepted: {"ds:<guid>": <time>},                             «that's intended» (backup.sh --part-accept)
#    copies: {<guid>: <guid of the original>}}                    unmounted datasets that are copies made with zfs send (parts_copy)
# Only a pool or disk that held at least one file of the share is in it. Without it (the first run after the update):
# settings.ini's id and locations, and the engine's own snapshots on the dataset.
#
# Missing is, for a share that is backed up:
#   base:<name>  a pool or disk the last run found files of it on is not mounted, or can't be read - also when it was taken
#                out of Unraid since: one click says that it was meant so (held until then)
#   ds:<guid>    a dataset that belongs into the share is here but not mounted (its key not loaded, not mounted) and was
#                backed up before
# Never missing: a pool, disk or dataset that is there without the files (moved, deleted, emptied by the mover), a dataset
# that was destroyed or renamed, canmount=off, a mountpoint elsewhere, what the setup leaves out, a pool or disk without a
# file of the share. And a pool that was renamed: the share's dataset is mounted on another one (its guid). Files moved to
# another pool or disk and the old one taken out before a run saw it empty: held, one click - that some of them lie elsewhere
# proves nothing about the others (a mover stopped half-way, a restore going on look the same), and a wrong yes costs every
# good state.
# Nor a copy made with zfs send that stays unmounted or locked, once it is sure and as long as its original is mounted (parts_copy).
#
# The memory counts only on the server that wrote it: sign holds two short hashes, of the flash drive's GUID (var.ini
# flashGUID) and of the mainboard's UUID (DMI product_uuid). Both survive an Unraid update, a new pool, new disks. Another
# server is one where both can be read, then and now, and BOTH differ: the memory doesn't count there - the run goes on with
# what is here, says so once if something of it isn't here, and writes its own. One of them different is this server with a
# new flash drive or mainboard - the very moment a disk isn't plugged in or a pool not imported: it counts. One that can't be
# read (then or now; a board's placeholder is none) proves nothing: it counts too (a hold too many costs a click, going on
# can cost every good state). Every run writes today's, also one that ends early (parts_sign_keep): a new flash drive and a
# new mainboard one after the other stay this server.
###############################################################################

PARTS_FILE="$UB_STATE/parts.json"
PARTS_HELD="$UB_STATE/parts-held.json"      # what is held now, for the page: {v: 1, time, run, held: [{key, kind, why, name, accept, sources: […]}]}
UB_DMI_UUID="${UB_DMI_UUID:-/sys/class/dmi/id/product_uuid}"

# the memory (parts_load)
declare -gA PM_SHARE=() PM_ON=() PM_G=() PM_PATH=() PM_DS=() PM_ACC=() PM_COPY=()
PM_RUN=""                                   # the run that wrote it
PM_STATE="none"                             # none | ours | foreign
PM_SIGN=""                                  # the memory's sign "flash|hw"
# what is missing (parts_look)
declare -ga PART_LIST=()                    # keys held, sorted
declare -gA PART_KIND=() PART_WHY=() PART_NAME=()   # key -> base|ds, gone|unreadable|locked|unmounted, pool/disk or dataset
declare -gA PART_IN=()                      # key -> lines "share<US>base<US>folder in the share ('' = all of it there)"
declare -gA PART_OK=()                      # key -> 1: missing, but accepted
declare -gA PART_AWAY=()                    # dataset not mounted -> its mountpoint (every one: nothing is written below it, nothing thinned)
declare -gA PART_SHARE=() PART_ITEM=()      # share, app:<n>, vm:<n> held -> key
declare -gA PART_SRC=()                     # key -> lines: the names of what is held for it
declare -gA PART_PKG=()                     # app package folder -> key: stays as it was
declare -gA PARTS_COPY=()                   # guid of an unmounted dataset that is a copy -> guid of its original (parts_copy)
declare -gA PARTS_ON=()                     # datasets mounted now (parts_unmounted)
PARTS_FOREIGN=""                            # the pools and disks another server's memory names that aren't here

# parts_sign -> PS_FLASH, PS_HW: this server's sign ('' = can't be read)
parts_sign() {
    local v h
    PS_FLASH=""; PS_HW=""
    v="$(sed -n 's/^flashGUID="\{0,1\}\([^"]*\)"\{0,1\}[[:space:]]*$/\1/p' "${UB_VAR_INI:-/var/local/emhttp/var.ini}" 2>/dev/null)"
    v="${v%%$'\n'*}"
    [[ -n "${v//[0-]/}" ]] && PS_FLASH="$(printf 'uso-flash %s' "${v,,}" | sha256sum | cut -c1-16)"
    v=""; [[ -r "$UB_DMI_UUID" ]] && { IFS= read -r v <"$UB_DMI_UUID"; } 2>/dev/null
    v="${v,,}"; v="${v//[[:space:]]/}"
    # boards that were never given one carry a placeholder, the same on many: no UUID at all ("Not Settable"), one byte over and
    # over (all 0, all f), only 0 and f, the counting ones (in both byte orders) and a Dell without its service tag
    [[ "$v" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] || v=""
    case "$v" in
        03000200-0400-0500-0006-000700080009|00020003-0004-0005-0006-000700080009) v="" ;;
        00010203-0405-0607-0809-0a0b0c0d0e0f|03020100-0504-0706-0809-0a0b0c0d0e0f) v="" ;;
        12345678-1234-5678-90ab-cddeefaabbcc|78563412-3412-7856-90ab-cddeefaabbcc) v="" ;;
        4c4c4544-0000-2010-8020-80c04f202020) v="" ;;
    esac
    h="${v//-/}"
    [[ -n "${h//[0f]/}" && -n "${h//${h:0:2}/}" ]] && PS_HW="$(printf 'uso-hw %s' "$v" | sha256sum | cut -c1-16)"
    return 0
}

# parts_load -> the memory into PM_*; PM_STATE
PARTS_READ_JQ='
def str: type == "string" and (test("[\u0000-\u001f]") | not);
def num: type == "number";
select(type == "object" and .v == 1 and (.shares | type) == "object")
| (["H", (.sign.flash? // "" | tostring), (.sign.hw? // "" | tostring), (.run? // "" | tostring)] | join("\u001f")),
  (.shares | to_entries[] | select(.key | str) | .key as $s | (["S", $s] | join("\u001f")),
    (.value.on? // {} | objects | to_entries[] | select(.key | str) | .key as $b | .value | objects
      | ["B", $s, $b, (.n // -1 | tostring), (.g // "" | tostring)] | join("\u001f"))),
  (.paths? // {} | objects | to_entries[] | select(.key | str) | .key as $p | .value | arrays | .[] | select(str) | ["P", $p, .] | join("\u001f")),
  (.ds? // {} | objects | to_entries[] | select((.key | test("^[0-9]+$")) and (.value | type) == "object" and (.value.name | str) and (.value.share | str) and (.value.rel | str))
    | ["D", .key, .value.name, .value.share, .value.rel] | join("\u001f")),
  (.accepted? // {} | objects | to_entries[] | select((.key | test("^ds:[0-9]+$")) and (.value | num)) | ["A", .key, (.value | floor | tostring)] | join("\u001f")),
  (.copies? // {} | objects | to_entries[] | select((.key | test("^[0-9]+$")) and (.value | str) and (.value | test("^[0-9]+$"))) | ["C", .key, .value] | join("\u001f"))'
parts_load() {
    local t a b c d out
    PM_SHARE=(); PM_ON=(); PM_G=(); PM_PATH=(); PM_DS=(); PM_ACC=(); PM_COPY=(); PM_STATE="none"; PM_SIGN=""; PM_RUN=""
    parts_sign
    [[ -f "$PARTS_FILE" && ! -L "$PARTS_FILE" ]] || return 0
    out="$(jq -r "$PARTS_READ_JQ" "$PARTS_FILE" 2>/dev/null)" || out=""
    [[ -n "$out" ]] || return 0                 # not readable or of another version: as if there were none
    PM_STATE="ours"
    while IFS=$'\x1f' read -r t a b c d; do
        case "$t" in
            H) PM_SIGN="$a|$b"; PM_RUN="$c"
               if [[ -n "$a" && -n "$PS_FLASH" && "$a" != "$PS_FLASH" && -n "$b" && -n "$PS_HW" && "$b" != "$PS_HW" ]]; then PM_STATE="foreign"; fi ;;
            S) PM_SHARE[$a]=1 ;;
            B) PM_ON[$a$'\x1f'$b]="$c"; PM_G[$a$'\x1f'$b]="$d" ;;
            P) PM_PATH[$a]+="$b"$'\n' ;;
            D) PM_DS[$a]="$b"$'\x1f'"$c"$'\x1f'"$d" ;;
            A) PM_ACC[$a]="$b" ;;
            C) PM_COPY[$a]="$b" ;;
        esac
    done <<<"$out"
    return 0
}

# parts_sign_keep - our memory with another sign than today's (a new flash drive or mainboard): today's at once, not only at
#   the end of a run that may end early (the backup place away, no room) - the other one may be next
parts_sign_keep() {
    local tmp="$UB_STATE/.parts.json.$$"
    [[ "$PM_STATE" == "ours" && "$PM_SIGN" != "$PS_FLASH|$PS_HW" ]] || return 0
    if jq -c --arg flash "$PS_FLASH" --arg hw "$PS_HW" '.sign = {flash: $flash, hw: $hw}' "$PARTS_FILE" >"$tmp" 2>/dev/null && [[ -s "$tmp" ]]; then
        chmod 600 "$tmp"; mv -f "$tmp" "$PARTS_FILE"
    fi
    rm -f "$tmp"
    return 0
}

# parts_cfg <key> - settings.ini's value as it is stored (setup.sh keeps it in OLD while it proposes)
parts_cfg() {
    if declare -p OLD >/dev/null 2>&1 && [[ -n "${OLD[$1]:-}" ]]; then printf '%s' "${OLD[$1]##*$'\n'}"; else cfg "$1"; fi
}

# parts_assigned <pool or disk> -> 1 only when Unraid knows no such pool, or the disk's slot is empty (only asked without a memory)
parts_assigned() {
    if [[ "$1" =~ ^disk[0-9]+$ ]]; then
        [[ -r "$UB_DISKS_INI" ]] || return 0
        awk -v b="$1" '/^\[/ { name = $0; gsub(/[\[\]"]/, "", name); if (name == b) seen = 1; next }
            name == b && /^id(Sb)?="[^"]+"/ { f = 1 }
            END { exit (f || !NR) ? 0 : 1 }' "$UB_DISKS_INI"
    else
        [[ ! -d "$UB_BOOT/config/pools" || -e "$UB_BOOT/config/pools/$1.cfg" ]]
    fi
}

# parts_split <path> -> PR_B (pool or disk, '' = /mnt/user), PR_S (share), PR_R (folder in it); 1 when it lies in no share
parts_split() {
    local r
    PR_B=""; PR_S=""; PR_R=""
    r="${1%/}"
    [[ "$r" == "$UB_MNT"/*/* ]] || return 1
    r="${r#"$UB_MNT"/}"; PR_B="${r%%/*}"; r="${r#*/}"
    [[ "$PR_B" == user || "$PR_B" == user0 ]] && PR_B=""
    PR_S="${r%%/*}"; [[ "$r" == */* ]] && PR_R="${r#*/}"
    [[ -n "$PR_S" ]]
}
# parts_over <folder> <folder> -> 0 when one is the other or lies in it ('' = the whole share)
parts_over() { [[ -z "$1" || -z "$2" || "$1" == "$2" || "$1" == "$2/"* || "$2" == "$1/"* ]]; }
# parts_filled <path> -> 0 when it is a file, or a folder with something in it
parts_filled() {
    local x
    [[ -d "$1" ]] || { [[ -e "$1" ]]; return; }
    for x in "$1"/* "$1"/.[!.]*; do [[ -e "$x" || -L "$x" ]] && return 0; done
    return 1
}
# parts_skip <base> -> 0 when it sleeps and the run must not wake it (asleep_pools = skip)
parts_skip() { [[ "${ASLEEP_POOLS:-wake}" == "skip" ]] && ub_base_sleeps "$1"; }
# parts_here <share> <folder> [without this base] [wake] -> 0 when a pool or disk that is here has something there (one
#   that sleeps is looked at only with wake)
parts_here() {
    local b
    for b in "${INV_BASES[@]}"; do
        [[ "$b" == "${3:-}" ]] && continue
        [[ -z "${4:-}" || "${UB_MODE:-}" == "part_look" ]] && ub_base_sleeps "$b" && continue
        parts_filled "${INV_BASE_PATH[$b]}/$1${2:+/$2}" && return 0
    done
    return 1
}

# parts_renamed <share> <base> -> 0 when the share's dataset of that pool is mounted on another one now (the pool was renamed)
parts_renamed() {
    local g="${PM_G[$1$'\x1f'$2]:-}" x ds sub
    [[ -n "$g" ]] || return 1
    while IFS='|' read -r x _ ds sub; do
        [[ -n "$x" && "$x" != "$2" && -z "$sub" && -n "$ds" && "${ZDS_GUID[$ds]:-}" == "$g" ]] && return 0
    done <<<"${INV_LOCS[$1]:-}"
    return 1
}

# parts_unmounted -> PART_AWAY: every dataset with a place below /mnt that isn't mounted (the kernel's table; one zfs call, inv_scan's)
parts_unmounted() {
    local i ds
    PART_AWAY=(); PARTS_ON=()
    (( ${#ZDS_MP[@]} )) || return 0
    for i in "${!MT_SOURCE[@]}"; do [[ "${MT_FSTYPE[$i]}" == "zfs" ]] && PARTS_ON[${MT_SOURCE[$i]}]=1; done
    for ds in "${!ZDS_MP[@]}"; do
        [[ "${ZDS_MP[$ds]}" == "$UB_MNT"/* && "${ZDS_CAN[$ds]}" != "off" && -z "${PARTS_ON[$ds]:-}" ]] && PART_AWAY[$ds]="${ZDS_MP[$ds]}"
    done
    return 0
}
# parts_below <path> -> 0 when it is or lies below the place of a dataset that isn't mounted: written there, it would be
#   hidden by the dataset later. A /mnt/user path: on any pool, unless another pool or disk has that folder with something in
#   it (an old copy of the share that stays unmounted is nothing to wait for)
parts_below() {
    local ds B S R d
    (( ${#PART_AWAY[@]} )) || return 1
    parts_split "$1" || return 1
    B="$PR_B"; S="$PR_S"; R="$PR_R"
    for ds in "${!PART_AWAY[@]}"; do
        parts_split "${PART_AWAY[$ds]}" || continue
        [[ "$PR_S" == "$S" && ( -z "$B" || "$B" == "$PR_B" ) ]] || continue
        [[ -z "$PR_R" || "$R" == "$PR_R" || "$R" == "$PR_R/"* ]] || continue
        if [[ -z "$B" ]]; then
            for d in "$UB_MNT"/*; do
                case "${d##*/}" in user|user0|addons|disks|remotes|rootshare|"$PR_B") continue ;; esac
                parts_skip "${d##*/}" && continue        # not asked: in doubt nothing is written
                parts_filled "$d/$S${PR_R:+/$PR_R}" && continue 2
            done
        fi
        PART_BELOW="$ds"; return 0
    done
    return 1
}
# parts_data_away -> 0 when the engine's data folder belongs on a dataset that isn't mounted (no settings.ini there): a new,
#   empty one below it would be hidden later. PART_BELOW: the dataset
parts_data_away() {
    local n mp can a b t
    local -A on=()
    [[ -e "$UB_SETTINGS" || "$UB_DATA" != "$UB_MNT"/* ]] && return 1
    command -v zfs >/dev/null 2>&1 || return 1
    while read -r a b t _; do [[ "$t" == "zfs" ]] && { mi_unescape "$a"; on[$MI]=1; }; done <"$UB_MOUNTS_FILE"
    PART_AWAY=()
    while IFS=$'\t' read -r n mp can; do
        [[ -n "$n" && "$mp" == "$UB_MNT"/* && "$can" != "off" && -z "${on[$n]:-}" ]] && PART_AWAY[$n]="$mp"
    done < <(zfs list -H -t filesystem -o name,mountpoint,canmount 2>/dev/null)
    parts_below "$UB_DATA"
}

# parts_unreadable <share> <base> -> 0 when it is listed there but can't be read (never for one that is simply gone)
parts_unreadable() {
    local r="${INV_BASE_PATH[$2]}" x
    find "$r/$1" -maxdepth 0 -empty >/dev/null 2>&1 && return 1
    find "$r" -maxdepth 0 -empty >/dev/null 2>&1 || return 0
    for x in "$r"/* "$r"/.[!.]*; do [[ "${x##*/}" == "$1" ]] && return 0; done
    return 1
}

# parts_why <base> -> gone, or unreadable: its disk is there, only its file system can't be mounted (disks.ini)
parts_why() {
    [[ -r "$UB_DISKS_INI" ]] && awk -v b="$1" '/^\[/ { name = $0; gsub(/[\[\]"]/, "", name); next }
        name == b && /^device="[^"]+"/ { d = 1 }
        name == b && /^status="DISK_NP/ { np = 1 }
        name == b && /^fsStatus="Unmountable/ { u = 1 }
        END { exit (d && u && !np) ? 0 : 1 }' "$UB_DISKS_INI" && { echo unreadable; return 0; }
    echo gone
}
# parts_copy <dataset> [its newest snapshot of ours] -> 0 when it is a copy made with zfs send, not something the engine ever
#   backed up there: that snapshot is of the very run that wrote the notes, the notes don't know the dataset (that run noted
#   every one it found mounted), and a dataset the notes do know, mounted now, carries the same snapshot (its guid) - so it
#   was taken there and came here with zfs send. Without the snapshot: noted as a copy before. Either way only while the
#   original is mounted: once that is gone, the copy may be what is left of the share
parts_copy() {
    local ds="$1" n="${2:-}" e g x own=""
    local -a at=()
    local -A of=()
    n="${n##*@}"
    if [[ -z "$n" ]]; then
        g="${PM_COPY[${ZDS_GUID[$ds]:-x}]:-}"
        [[ -n "$g" ]] || return 1
        for e in "${!PARTS_ON[@]}"; do [[ "${ZDS_GUID[$e]:-}" == "$g" ]] && { PARTS_COPY[${ZDS_GUID[$ds]}]="$g"; return 0; }; done
        return 1
    fi
    [[ "$PM_STATE" == "ours" && -n "$PM_RUN" && "$n" == "$SNAP_PREFIX$PM_RUN" && -z "${PM_DS[${ZDS_GUID[$ds]:-x}]:-}" ]] || return 1
    for e in "${!PARTS_ON[@]}"; do
        g="${ZDS_GUID[$e]:-}"
        [[ "$e" != "$ds" && "$g" =~ ^[0-9]+$ && -n "${PM_DS[$g]:-}" ]] || continue
        parts_skip "${e%%/*}" && continue
        at+=( "$e@$n" ); of[$e@$n]="$g"
    done
    (( ${#at[@]} )) || return 1
    while IFS=$'\t' read -r x g; do
        [[ "$g" =~ ^[0-9]+$ ]] || continue
        if [[ "$x" == "$ds@$n" ]]; then own="$g"; elif [[ -n "$own" && "$g" == "$own" ]]; then PARTS_COPY[${ZDS_GUID[$ds]}]="${of[$x]:-0}"; return 0; fi
    done < <(zfs list -H -p -t snapshot -o name,guid "$ds@$n" 2>/dev/null; zfs list -H -p -t snapshot -o name,guid "${at[@]}" 2>/dev/null)
    return 1
}

parts_add() { # parts_add <key> <kind> <why> <name> <share> <base> <folder>
    [[ -n "${PART_KIND[$1]:-}" ]] || { PART_KIND[$1]="$2"; PART_WHY[$1]="$3"; PART_NAME[$1]="$4"; }
    PART_IN[$1]+="$5"$'\x1f'"$6"$'\x1f'"$7"$'\n'
}

# parts_look - after inv_scan (docker_load, vm_load): what is missing (PART_*), and the inventory put right - a share whose
#   own dataset isn't mounted doesn't lie in the empty folder that shows there, one wholly away stays a share. Reads only;
#   in a normal night one jq call and one find
parts_look() {
    local s b k ds l p g id src why t n f sh rel top cover own
    local -a paths=() excl=() locs=() keys=()
    local -A cand=() off=() md=()
    PART_LIST=(); PART_KIND=(); PART_WHY=(); PART_NAME=(); PART_IN=(); PART_OK=(); PART_SHARE=(); PART_ITEM=(); PART_SRC=(); PART_PKG=()
    PARTS_FOREIGN=""; PARTS_COPY=()
    parts_load
    parts_unmounted
    while IFS= read -r s; do [[ -n "$s" ]] && share_name_ok "$s" && md[$s]="$(share_mode "$s")"; done < <(cfg_names share)
    if [[ "$PM_STATE" == "foreign" ]]; then
        # said only when something of it isn't here - once, this run writes its own memory
        for k in "${!PM_ON[@]}"; do
            s="${k%$'\x1f'*}"; b="${k#*$'\x1f'}"
            [[ "${md[$s]:-off}" != "off" && -z "${INV_BASE_PATH[$b]:-}" && ", $PARTS_FOREIGN, " != *", $b, "* ]] && PARTS_FOREIGN+="${PARTS_FOREIGN:+, }$b"
        done
        PM_SHARE=(); PM_ON=(); PM_G=(); PM_PATH=(); PM_DS=(); PM_ACC=(); PM_COPY=()
    fi

    # --- pools and disks
    for k in "${!PM_ON[@]}"; do
        s="${k%$'\x1f'*}"; b="${k#*$'\x1f'}"
        [[ "${md[$s]:-off}" != "off" ]] || continue
        if [[ -z "${INV_BASE_PATH[$b]:-}" ]]; then
            parts_renamed "$s" "$b" || parts_add "base:$b" base "$(parts_why "$b")" "$b" "$s" "$b" ""
        elif ! ub_base_sleeps "$b"; then paths+=( "${INV_BASE_PATH[$b]}/$s" ); fi
    done
    if (( ${#paths[@]} )) && ! find "${paths[@]}" -maxdepth 0 -empty >/dev/null 2>&1; then
        for p in "${paths[@]}"; do
            parts_split "$p"; s="$PR_S"; b="$PR_B"
            parts_unreadable "$s" "$b" && parts_add "base:$b" base unreadable "$b" "$s" "$b" ""
        done
    fi
    # no memory of the share on this server (the first run after the update): where settings.ini says it lay
    if [[ "$PM_STATE" != "foreign" ]]; then
        for s in "${!md[@]}"; do
            [[ -z "${PM_SHARE[$s]:-}" && "${md[$s]}" != "off" ]] || continue
            IFS=',' read -r -a locs <<<"$(parts_cfg "share|$s|locations")"
            for b in "${locs[@]}"; do
                b="${b//[[:space:]]/}"
                [[ "$b" =~ ^[A-Za-z0-9._-]+$ && -z "${INV_BASE_PATH[$b]:-}" ]] && parts_assigned "$b" && parts_add "base:$b" base "$(parts_why "$b")" "$b" "$s" "$b" ""
            done
        done
    fi

    # --- datasets here but not mounted
    if (( ${#PART_AWAY[@]} )); then
        for n in "${VM_NAMES[@]}"; do            # a VM left out of the snapshots: its folder is nobody's loss
            [[ "$(vm_mode "$n")" == "off" ]] || continue
            while IFS='|' read -r t src _; do [[ -n "$src" ]] && off[${src%/*}]=1; done <<<"${VM_DISKS[$n]:-}"
        done
        for ds in "${!PART_AWAY[@]}"; do
            parts_split "${PART_AWAY[$ds]}" || continue
            s="$PR_S"; b="$PR_B"; rel="$PR_R"
            [[ -n "${INV_BASE_PATH[$b]:-}" && "${md[$s]:-off}" != "off" ]] || continue
            ub_prune_own "$ds" || continue       # a partner's copy here, the storeroom
            mapfile -t excl < <(cfg_list "share|$s|exclude_dataset")
            in_list "$ds" "${excl[@]}" || _parent_excluded "$ds" "${excl[@]}" && continue
            [[ -n "$rel" && ( -n "${off[${PART_AWAY[$ds]}]:-}" || -n "${off[$UB_MNT/user/$s/$rel]:-}" ) ]] && continue
            g="${ZDS_GUID[$ds]:-}"; [[ "$g" =~ ^[0-9]+$ ]] || continue
            # backed up before? the memory, the share's id, or a snapshot of the engine's on it
            if [[ -z "${PM_DS[$g]:-}" && "$(parts_cfg "share|$s|id")" != "zfs:$g" ]]; then
                parts_copy "$ds" && continue
                if [[ -z "${PM_COPY[$g]:-}" ]]; then
                    own="$(zfs list -H -t snapshot -o name -s creation -d 1 "$ds" 2>/dev/null | snap_filter)"
                    [[ -n "$own" ]] || continue
                    parts_copy "$ds" "${own##*$'\n'}" && continue
                fi
            fi
            cand[$ds]="$s"$'\x1f'"$b"$'\x1f'"$rel"
        done
        for ds in "${!cand[@]}"; do
            p="${PART_AWAY[$ds]}"; top=1         # the upmost one is enough
            for k in "${!cand[@]}"; do [[ "$p" == "${PART_AWAY[$k]}/"* ]] && { top=0; break; }; done
            (( top )) || continue
            IFS=$'\x1f' read -r s b rel <<<"${cand[$ds]}"
            k="ds:${ZDS_GUID[$ds]}"
            [[ -n "${PM_ACC[$k]:-}" ]] && PART_OK[$k]=1
            why=unmounted; [[ "${ZDS_KEY[$ds]:-}" == "unavailable" ]] && why=locked
            parts_add "$k" ds "$why" "$ds" "$s" "$b" "$rel"
        done
    fi

    (( ${#PART_KIND[@]} )) || return 0
    mapfile -t keys < <(printf '%s\n' "${!PART_KIND[@]}" | LC_ALL=C sort)
    for k in "${keys[@]}"; do [[ -n "${PART_OK[$k]:-}" ]] || PART_LIST+=( "$k" ); done

    # --- the inventory put right
    for k in "${keys[@]}"; do
        while IFS=$'\x1f' read -r s b rel; do
            [[ -n "$s" ]] || continue
            [[ "${PART_KIND[$k]}" == "ds" && -z "$rel" ]] && parts_unlist "$s" "$b"
            inv_has_share "$s" || { INV_SHARES+=( "$s" ); INV_LOCS[$s]=""; INV_CHILDREN[$s]=""; INV_NOTE[$s]=""; INV_ID[$s]=""; INV_GB[$s]=""; INV_BYTES[$s]=""
                                    INV_METHOD[$s]="none"; INV_LAYOUT[$s]="none"; }
        done <<<"${PART_IN[$k]}"
    done

    # --- what is held for it
    local -A items=()
    while IFS='|' read -r t n f; do [[ -n "$t" ]] && items["$t:$n"]=1; done < <(kopia_items)
    for k in "${PART_LIST[@]}"; do
        for l in "${!items[@]}"; do
            while IFS='|' read -r sh rel; do
                [[ -n "$sh" ]] && parts_touch "$UB_MNT/user/$sh/$rel" "$k" || continue
                [[ -n "${PART_ITEM[$l]:-}" ]] || PART_ITEM[$l]="$k"
                PART_SRC[$k]+="${l#*:}"$'\n'; break
            done < <(kopia_item_parts "${l%%:*}" "${l#*:}" "-")
        done
        while IFS=$'\x1f' read -r s b rel; do
            [[ -n "$s" ]] || continue
            # a folder in the share that its own source doesn't hold (left out by a rule, an app's or VM's own): not the share
            if [[ -n "$rel" && "${md[$s]:-}" == "kopia" ]] && is_yes "${KOPIA_ENABLED:-no}"; then
                cover=""
                for l in "${!items[@]}"; do
                    while IFS='|' read -r sh p; do [[ "$sh" == "$s" && ( "$rel" == "$p" || "$rel" == "$p/"* ) ]] && cover=1; done < <(kopia_item_parts "${l%%:*}" "${l#*:}" "-")
                done
                [[ -n "$cover" ]] && continue
                share_rules_hide "$s" "${rel%%/*}" && { PART_SRC[$k]+="$s/$rel"$'\n'; continue; }
            fi
            [[ -n "${PART_SHARE[$s]:-}" ]] || PART_SHARE[$s]="$k"
            PART_SRC[$k]+="$s"$'\n'
        done <<<"${PART_IN[$k]}"
        PART_SRC[$k]="$(printf '%s' "${PART_SRC[$k]:-}" | LC_ALL=C sort -u)"
    done
    return 0
}

# parts_unlist <share> <base> - the share doesn't lie there now (its dataset isn't mounted, only the empty folder shows)
parts_unlist() {
    local s="$1" b m rest out="" n=0 live=0
    while IFS='|' read -r b m rest; do
        [[ -n "$b" && "$b" != "$2" ]] || continue
        out+="$b|$m|$rest"$'\n'; n=$((n+1)); [[ "$m" == "live" ]] && live=1
    done <<<"${INV_LOCS[$s]:-}"
    INV_LOCS[$s]="$out"; INV_GB[$s]=""; INV_BYTES[$s]=""
    INV_CHILDREN[$s]="$(sed -n "\\#^$2|#!p" <<<"${INV_CHILDREN[$s]:-}" | sed '/^$/d')"; [[ -n "${INV_CHILDREN[$s]}" ]] && INV_CHILDREN[$s]+=$'\n'
    if (( n == 0 )); then INV_METHOD[$s]="none"; INV_LAYOUT[$s]="none"; INV_ID[$s]=""
    elif (( live )); then INV_METHOD[$s]="live"; INV_LAYOUT[$s]="live"
    else
        INV_METHOD[$s]="snap"
        if (( n == 1 )); then INV_LAYOUT[$s]="single"; elif [[ -n "${INV_CHILDREN[$s]}" ]]; then INV_LAYOUT[$s]="split"; else INV_LAYOUT[$s]="overlay"; fi
    fi
    return 0
}

# parts_touch <path> [key] -> 0 when what lay at that path (/mnt/user/... or /mnt/<pool>/...) is on a missing part (held, not
#   accepted; only that one with a key): PT_KEY. Known from the memory's paths; without: nothing of it is here now
parts_touch() {
    local B S R k s b rel known
    local -a ks=( "${PART_LIST[@]}" )
    PT_KEY=""
    (( ${#ks[@]} )) && parts_split "$1" || return 1
    B="$PR_B"; S="$PR_S"; R="$PR_R"
    [[ -n "${2:-}" ]] && ks=( "$2" )
    known="${PM_PATH[$S${R:+/$R}]:-}"
    for k in "${ks[@]}"; do
        while IFS=$'\x1f' read -r s b rel; do
            [[ "$s" == "$S" && ( -z "$B" || "$B" == "$b" ) ]] || continue
            parts_over "$R" "$rel" || continue
            if [[ -n "$known" ]]; then grep -Fxq -- "$b" <<<"$known" || continue
            elif [[ -z "$rel" && -n "$R" ]]; then parts_here "$S" "$R" "$b" && continue; fi
            PT_KEY="$k"; return 0
        done <<<"${PART_IN[$k]}"
    done
    return 1
}

# parts_names <key> -> the names of what is held for it, ", " between them (at most ~160 characters)
parts_names() {
    local n out="" more=0
    while IFS= read -r n; do
        [[ -n "$n" ]] || continue
        if (( ${#out} + ${#n} > 160 )); then more=$((more+1)); else out+="${out:+, }$n"; fi
    done <<<"${PART_SRC[$1]:-}"
    printf '%s' "$out"; (( more )) && printf ', … (+%s)' "$more"
    return 0
}
# parts_text <key> - the sentence in English (the log, drift.txt); the office has its own words (warn_code.part_*)
parts_text() {
    local n="${PART_NAME[$1]}" t
    local of; of="$(parts_names "$1")"
    case "${PART_WHY[$1]}" in
        locked)     t="The encrypted dataset $n is locked, its content can't be read. So not backed up: $of. The earlier backups stay. Unlock it, and the next backup goes on by itself." ;;
        unmounted)  t="The dataset $n is not mounted, its content isn't there. So not backed up: $of. The earlier backups stay. Mount it, and the next backup goes on by itself." ;;
        unreadable) t="$n is there but can't be read. So not backed up: $of. The earlier backups stay. Look at it on Unraid's page Main. Once it can be read again, the next backup goes on by itself." ;;
        *)          t="$n is missing, and files of these were on it: $of. So they aren't backed up; the earlier backups stay. Once $n is back, the next backup goes on by itself. If you removed or renamed $n, or moved the files, say so on Mr. Backupsy's page («That's intended…»)." ;;
    esac
    printf '%s' "$t"
}

# parts_place -> 0 when the backup place itself is missing: PT_KEY. Its dataset not mounted: always (a package written into
#   the empty folder would be hidden later); its pool or disk away: when nothing of it is here
parts_place() {
    local k s rel
    [[ -n "${DUMPS_SHARE:-}" ]] || return 1
    for k in "${!PART_OK[@]}"; do       # «that's intended» doesn't make the empty folder a place
        while IFS=$'\x1f' read -r s _ rel; do
            [[ "$s" == "$DUMPS_SHARE" ]] && parts_over "$(dumps_rel)" "$rel" && { PT_KEY="$k"; return 0; }
        done <<<"${PART_IN[$k]}"
    done
    parts_touch "$UB_MNT/user/$DUMPS_SHARE/$(dumps_rel)" || return 1
    [[ "${PART_KIND[$PT_KEY]}" == "ds" ]] && return 0
    ! parts_here "$DUMPS_SHARE" "$(dumps_rel)" "" wake       # the place's pool is woken by every run
}

# parts_held_write - state/parts-held.json for the page; none held: no file
parts_held_write() {
    local tmp="$UB_STATE/.parts-held.json.$$" k n place=""
    (( ${#PART_LIST[@]} )) || { rm -f "$PARTS_HELD"; return 0; }
    parts_place && place="$PT_KEY"
    if { for k in "${PART_LIST[@]}"; do
             printf 'K\x1f%s\x1f%s\x1f%s\x1f%s\x1f%s\n' "$k" "${PART_KIND[$k]}" "${PART_WHY[$k]}" "${PART_NAME[$k]}" \
                 "$([[ "${PART_WHY[$k]}" == "unreadable" || ( "$k" == "$place" && "${PART_KIND[$k]}" == "ds" ) ]] && echo no || echo yes)"
             while IFS= read -r n; do if [[ -n "$n" ]]; then printf 'N\x1f%s\n' "$n"; fi; done <<<"${PART_SRC[$k]:-}"
             for n in "${!PART_SHARE[@]}"; do if [[ "${PART_SHARE[$n]}" == "$k" ]]; then printf 'R\x1fshare:%s\n' "$n"; fi; done
             for n in "${!PART_ITEM[@]}"; do if [[ "${PART_ITEM[$n]}" == "$k" ]]; then printf 'R\x1f%s\n' "$n"; fi; done
         done; } | jq -Rnc --argjson time "$(date +%s)" --arg run "${TS:-}" '
            reduce (inputs | split("\u001f")) as $l ({v: 1, time: $time, run: $run, held: []};
              if $l[0] == "K" then .held += [{key: $l[1], kind: $l[2], why: $l[3], name: $l[4], accept: ($l[5] == "yes"), sources: [], rows: []}]
              elif $l[0] == "N" then .held[-1].sources += [$l[1]]
              elif $l[0] == "R" then .held[-1].rows += [$l[1]] else . end)
            | .held |= map(.rows |= sort)' >"$tmp" 2>/dev/null; then
        chmod 600 "$tmp"; mv -f "$tmp" "$PARTS_HELD"
    fi
    rm -f "$tmp"
    return 0
}

# parts_say - what the run or the check says about it, before anything is stopped or written: an error per missing part,
#   never «changed since the setup» (there is nothing to apply); the drift messages that take the missing part for a change
#   of the user's go; the backup place itself missing ends the run here
parts_say() {
    local i k c s kv n
    local -a d=() dc=() dp=()
    if (( ${#PART_KIND[@]} )); then
        for i in "${!DRIFT[@]}"; do
            c="${DRIFT_CODE[$i]%%$'\x1f'*}"; n="${DRIFT_PARAMS[$i]}"$'\x1f'; s=""
            case "$c" in
                share_gone|share_empty|share_moved) [[ "$n" == name=* ]] && { s="${n#name=}"; s="${s%%$'\x1f'*}"; } ;;
                source_part_unsnapped) [[ "$n" == *$'\x1f'share=* ]] && { s="${n#*$'\x1f'share=}"; s="${s%%$'\x1f'*}"; } ;;
            esac
            [[ -n "$s" ]] && parts_share_away "$s" && continue
            d+=( "${DRIFT[$i]}" ); dc+=( "${DRIFT_CODE[$i]}" ); dp+=( "${DRIFT_PARAMS[$i]}" )
        done
        DRIFT=( "${d[@]}" ); DRIFT_CODE=( "${dc[@]}" ); DRIFT_PARAMS=( "${dp[@]}" )
    fi
    for k in "${PART_LIST[@]}"; do
        err_code "part_${PART_WHY[$k]}" "$(parts_text "$k")" sources="$(parts_names "$k")" part="${PART_NAME[$k]}" key="$k"
    done
    for k in "${!PART_OK[@]}"; do log "  ${PART_NAME[$k]} is not mounted - you said that's intended: the backup goes on without it (until it is mounted again)"; done
    if [[ -n "$PARTS_FOREIGN" && "${UB_MODE:-backup}" == "backup" ]]; then
        warn_code part_other_server "The backup's notes were written on another server and name pools or disks that aren't here: $PARTS_FOREIGN - the backup goes on with what is here, from now on with notes of its own" parts="$PARTS_FOREIGN"
    fi
    if [[ "${DRY:-0}" != "1" ]] && [[ "${UB_MODE:-}" == "backup" || "${UB_MODE:-}" == "check" ]]; then parts_held_write; fi
    [[ "${UB_MODE:-}" == "backup" && "${DRY:-0}" != "1" ]] && parts_sign_keep
    if [[ "${UB_MODE:-}" == "backup" ]] && parts_place; then
        die_code place_part_missing "The backup place '$DUMPS_SHARE' isn't there: ${PART_NAME[$PT_KEY]} is missing or not mounted - nothing was stopped, nothing backed up. Bring it back, or choose another place in Mr. Backupsy's setup" \
            share="$DUMPS_SHARE" part="${PART_NAME[$PT_KEY]}"
    fi
    return 0
}
# parts_share_away <share> -> 0 when a part of it is missing (held, or a dataset accepted)
parts_share_away() {
    local k
    for k in "${!PART_IN[@]}"; do [[ $'\n'"${PART_IN[$k]}" == *$'\n'"$1"$'\x1f'* ]] && return 0; done
    return 1
}

# parts_src <Kopia source> - not uploaded this run, why part_missing (said so only when Kopia runs at all)
parts_src() {
    [[ "$KOPIA_OK" == "yes" && "$SKIPK" != "1" ]] || return 0
    ST_KOPIA_SKIPPED+=( "$1" ); ST_KOPIA_SKIPPED_WHY[$1]="part_missing"
    log "  Kopia: $1 - not uploaded, a part of it is missing (its earlier states stay)"
}
# parts_plan - the held sources out of the run's plan (after plan_build and the Kopia check); their shares stay mounted
#   where another source needs them
parts_plan() {
    local s l t n f sh
    local -a kk=() ki=() km=()
    local -A need=()
    (( ${#PART_LIST[@]} )) || return 0
    for s in "${PLAN_KOPIA[@]}"; do if [[ -n "${PART_SHARE[$s]:-}" ]]; then parts_src "$s"; else kk+=( "$s" ); need[$s]=1; fi; done
    if is_yes "$KOPIA_ENABLED"; then             # wholly away: not in the plan at all
        for s in "${!PART_SHARE[@]}"; do [[ "$(share_mode "$s")" == "kopia" ]] && ! in_list "$s" "${PLAN_KOPIA[@]}" && parts_src "$s"; done
    fi
    PLAN_KOPIA=( "${kk[@]}" )
    for l in "${PLAN_KITEMS[@]}"; do
        IFS='|' read -r t n f <<<"$l"
        if [[ -n "${PART_ITEM[$t:$n]:-}" ]]; then parts_src "$t:$n"; continue; fi
        ki+=( "$l" )
        while IFS='|' read -r sh _; do [[ -n "$sh" ]] && need[$sh]=1; done < <(kopia_item_parts "$t" "$n")
    done
    PLAN_KITEMS=( "${ki[@]}" )
    for s in "${PLAN_MOUNT[@]}"; do [[ -n "${need[$s]:-}" ]] && km+=( "$s" ); done
    PLAN_MOUNT=( "${km[@]}" )
    return 0
}
# parts_unit <partner unit> -> 0 when its own dataset is the missing part (a child dataset in it never travels with it)
parts_unit() {
    local k s rel u="$1" t src f
    (( ${#PART_LIST[@]} )) || return 1
    case "$u" in
        place|share:*)
            if [[ "$u" == place ]]; then u="$DUMPS_SHARE"; else u="${u#share:}"; fi
            for k in "${PART_LIST[@]}"; do
                while IFS=$'\x1f' read -r s _ rel; do [[ "$s" == "$u" && -z "$rel" ]] && return 0; done <<<"${PART_IN[$k]}"
            done ;;
        vm:*)  while IFS='|' read -r t src _; do [[ -n "$src" ]] && parts_touch "$src" && return 0; done <<<"${VM_DISKS[${u#vm:}]:-}" ;;
        app:*) while IFS= read -r f; do [[ -n "$f" ]] && parts_touch "$UB_MNT/user/$f" && return 0; done <<<"$(cfg_list "app|${u#app:}|folder")" ;;
    esac
    return 1
}

# parts_local -> lines "share:<s><US>skipped<US>part_missing" for results.json (results_local_json), every held share
parts_local() {
    local s
    for s in "${!PART_SHARE[@]}"; do printf 'share:%s\x1fskipped\x1fpart_missing\n' "$s"; done
}

# parts_pkgs - the app packages that stay as they were (after pkg_plan): an app whose configuration, database or Compose
#   folder is on the missing part started on an empty folder, if at all - its dump would be an empty one over the good one.
#   A media folder that is away says nothing about the app's package
parts_pkgs() {
    local f c src r
    PART_PKG=()
    (( ${#PART_LIST[@]} )) || return 0
    app_cfg_rel_load
    for f in "${PKG_APPS[@]}"; do
        while IFS= read -r c; do
            [[ -n "$c" ]] || continue
            while IFS='|' read -r src _; do
                [[ -n "$src" ]] && parts_split "$src" || continue
                r="$PR_S${PR_R:+/$PR_R}"
                [[ "$r" == "$APP_CFG_REL/"?* ]] || cfg_has "dump|$c" || continue
                parts_touch "$src" && { PART_PKG[$f]="$PT_KEY"; break 2; }
            done <<<"${CT_BINDS[$c]:-}"
        done <<<"${PKG_APP_MEMBERS[$f]}"
        [[ -n "${PART_PKG[$f]:-}" ]] && continue
        src="${PKG_PROJ_WD[${PKG_APP_NAME[$f]}]:-}"
        [[ "${PKG_APP_TYPE[$f]}" == "compose" && -n "$src" ]] && parts_touch "$src" && PART_PKG[$f]="$PT_KEY"
    done
    for f in "${!PART_PKG[@]}"; do log "  Package of '${PKG_APP_NAME[$f]}': stays as it was, ${PART_NAME[${PART_PKG[$f]}]} is missing"; done
    return 0
}
# parts_pkg_keep <package folder> <new> <old> -> 0 when the old package stays (the new one dropped)
parts_pkg_keep() {
    [[ -n "${PART_PKG[$1]:-}" && -f "$3/manifest.json" ]] || return 1
    rm -rf -- "$2"
    PKG_FILES[apps/$1]="$(find "$3" -type f 2>/dev/null | wc -l)"
    PKG_BYTES[apps/$1]="$(du -sb "$3" 2>/dev/null | cut -f1)"; is_uint "${PKG_BYTES[apps/$1]}" || PKG_BYTES[apps/$1]=0
    PKG_KEPT[apps/$1]="${PKG_FILES[apps/$1]//[!0-9]/}"
    return 0
}

# --- the memory written -------------------------------------------------------
# parts_files <share> <base> -> PN (entries at its top), 1 when no file lies there (nothing the engine writes itself counts).
#   Looks only at that pool or disk
parts_files() {
    local p="${INV_BASE_PATH[$2]}/$1" x
    local -a all=()
    PN=0
    mapfile -d '' -t all < <(find "$p" -mindepth 1 -maxdepth 1 -printf '%f\0' 2>/dev/null)
    for x in "${all[@]}"; do
        [[ "$x" == .zfs || "$x" == lost+found || "$x" == "$UB_INSIDE_DIR"* ]] || ub_storeroom "$x" || PN=$((PN+1))
    done
    (( PN > 0 )) && [[ -n "$(timeout 20 find "$p" -name "$UB_INSIDE_DIR*" -prune -o -type f -print -quit 2>/dev/null)" ]]
}

# parts_remember - state/parts.json from what is here now (a real run, after the snapshots and the restart; again at its
#   end when a disk slept the first time and Kopia has read it since). What is held keeps what was noted of it, and so does
#   a pool or disk that sleeps: nothing is woken for this
declare -gA PARTS_SLEPT=()
parts_remember() {
    local s b m ds sub k c l g mp src r x t n f tmp="$UB_STATE/.parts.json.$$"
    local -A slept=() held=() path=() old=()
    local -a lines=()
    parts_load
    if [[ "$PM_STATE" == "foreign" ]]; then PM_SHARE=(); PM_ON=(); PM_G=(); PM_PATH=(); PM_DS=(); PM_ACC=(); PM_COPY=(); fi
    for b in "${INV_BASES[@]}"; do ub_base_asleep "$b" && slept[$b]=1; done
    for k in "${PART_LIST[@]}"; do
        while IFS=$'\x1f' read -r s b r; do [[ -n "$s" && -z "$r" ]] && held[$s$'\x1f'$b]=1; done <<<"${PART_IN[$k]}"
    done
    note_old() { # <share> <base> - as it was noted; never noted: only that it belongs there
        local k="$1"$'\x1f'"$2"
        lines+=( "B"$'\x1f'"$k"$'\x1f'"${PM_ON[$k]:--1}"$'\x1f'"${PM_G[$k]:-}" )
    }
    while IFS= read -r s; do
        [[ -n "$s" && "$(share_mode "$s")" != "off" ]] && share_name_ok "$s" || continue
        in_list "$s" "${PLAN_DELETED[@]}" && continue
        lines+=( "S"$'\x1f'"$s" )
        for k in "${!held[@]}"; do [[ "${k%%$'\x1f'*}" == "$s" ]] && note_old "$s" "${k#*$'\x1f'}"; done
        while IFS='|' read -r b m ds sub; do
            [[ -n "$b" && -z "${held[$s$'\x1f'$b]:-}" ]] || continue
            g=""; [[ "$m" == "zfs" && -z "$sub" ]] && { g="${ZDS_GUID[$ds]:-}"; [[ "$g" =~ ^[0-9]+$ ]] && lines+=( "D"$'\x1f'"$g"$'\x1f'"$ds"$'\x1f'"$s"$'\x1f' ) || g=""; }
            if [[ -n "${slept[$b]:-}" ]]; then
                [[ -n "${PM_ON[$s$'\x1f'$b]:-}" ]] && note_old "$s" "$b"
                continue
            fi
            parts_files "$s" "$b" || continue
            lines+=( "B"$'\x1f'"$s"$'\x1f'"$b"$'\x1f'"$PN"$'\x1f'"$g" )
        done <<<"${INV_LOCS[$s]:-}"
        while IFS='|' read -r b ds mp; do
            [[ -n "$ds" && "${ZDS_GUID[$ds]:-}" =~ ^[0-9]+$ ]] && lines+=( "D"$'\x1f'"${ZDS_GUID[$ds]}"$'\x1f'"$ds"$'\x1f'"$s"$'\x1f'"${mp#"${INV_BASE_PATH[$b]}/$s/"}" )
        done < <(plan_children "$s")
    done < <(cfg_names share)
    for k in "${!PART_KIND[@]}"; do
        [[ "${PART_KIND[$k]}" == "ds" ]] || continue
        IFS=$'\x1f' read -r s b r <<<"${PART_IN[$k]%%$'\n'*}"
        # a copy held because its original isn't mounted stays noted as a copy: the original back, it is one again
        if [[ -n "${PM_COPY[${k#ds:}]:-}" ]]; then lines+=( "C"$'\x1f'"${k#ds:}"$'\x1f'"${PM_COPY[${k#ds:}]}" )
        else lines+=( "D"$'\x1f'"${k#ds:}"$'\x1f'"${PART_NAME[$k]}"$'\x1f'"$s"$'\x1f'"$r" ); fi
        [[ -n "${PART_OK[$k]:-}" ]] && lines+=( "A"$'\x1f'"$k"$'\x1f'"${PM_ACC[$k]:-0}" )
    done
    for g in "${!PARTS_COPY[@]}"; do lines+=( "C"$'\x1f'"$g"$'\x1f'"${PARTS_COPY[$g]}" ); done
    # the folders of apps and VMs with a source of their own, what parts_pkgs asks for, the backup place
    while IFS='|' read -r t n f; do
        [[ -n "$t" ]] || continue
        while IFS='|' read -r s r; do [[ -n "$s" ]] && path["$s/$r"]=1; done < <(kopia_item_parts "$t" "$n" "-")
    done < <(kopia_items)
    app_cfg_rel_load
    for c in "${CT_NAMES[@]}"; do
        while IFS='|' read -r src _; do
            [[ -n "$src" ]] && parts_split "$src" || continue
            r="$PR_S${PR_R:+/$PR_R}"
            [[ "$r" == "$APP_CFG_REL/"?* ]] || cfg_has "dump|$c" || continue
            path[$r]=1
        done <<<"${CT_BINDS[$c]:-}"
    done
    for n in "${!PKG_PROJ_WD[@]}"; do parts_split "${PKG_PROJ_WD[$n]}" && path["$PR_S${PR_R:+/$PR_R}"]=1; done
    [[ -n "${DUMPS_SHARE:-}" ]] && path["$DUMPS_SHARE/$(dumps_rel)"]=1
    for r in "${!path[@]}"; do
        [[ "$r" != *[[:cntrl:]]* ]] || continue
        s="${r%%/*}"; x=""; [[ "$r" == */* ]] && x="${r#*/}"
        old=(); while IFS= read -r b; do [[ -n "$b" ]] && old[$b]=1; done <<<"${PM_PATH[$r]:-}"
        for b in "${INV_BASES[@]}"; do
            if [[ -n "${slept[$b]:-}" ]]; then [[ -n "${old[$b]:-}" ]] && lines+=( "P"$'\x1f'"$r"$'\x1f'"$b" )
            elif parts_filled "${INV_BASE_PATH[$b]}/$r" || { [[ -n "${old[$b]:-}" ]] && parts_touch "${INV_BASE_PATH[$b]}/$r"; }; then lines+=( "P"$'\x1f'"$r"$'\x1f'"$b" ); fi
        done
        for b in "${!old[@]}"; do            # on a pool or disk that is away and held
            [[ -z "${INV_BASE_PATH[$b]:-}" && -n "${held[$s$'\x1f'$b]:-}" ]] && lines+=( "P"$'\x1f'"$r"$'\x1f'"$b" )
        done
    done
    unset -f note_old
    parts_sign
    if printf '%s\n' "${lines[@]}" | jq -Rnc --arg flash "$PS_FLASH" --arg hw "$PS_HW" --arg run "${TS:-}" --argjson time "$(date +%s)" '
            def n: tonumber? // 0;
            reduce (inputs | select(length > 0) | split("\u001f")) as $l
              ({v: 1, run: $run, time: $time, sign: {flash: $flash, hw: $hw}, shares: {}, paths: {}, ds: {}, accepted: {}, copies: {}};
               if   $l[0] == "S" then .shares[$l[1]] = {on: {}}
               elif $l[0] == "B" then .shares[$l[1]].on[$l[2]] = {n: ($l[3] | n), g: $l[4]}
               elif $l[0] == "P" then .paths[$l[1]] += [$l[2]]
               elif $l[0] == "D" then .ds[$l[1]] = {name: $l[2], share: $l[3], rel: $l[4]}
               elif $l[0] == "A" then .accepted[$l[1]] = ($l[2] | n)
               elif $l[0] == "C" then .copies[$l[1]] = $l[2]
               else . end)' >"$tmp" 2>/dev/null && [[ -s "$tmp" ]]; then
        chmod 600 "$tmp"; mv -f "$tmp" "$PARTS_FILE"
    else
        log "  The notes of what lies where (parts.json) could not be written - the last ones stay"
    fi
    rm -f "$tmp"
    PARTS_SLEPT=(); for b in "${!slept[@]}"; do PARTS_SLEPT[$b]=1; done
    return 0
}

# parts_net (Kopia's list of snapshots on stdin) - the net below all this, for what nobody thought of: a source that went up
#   with no file at all this run, while every state before had some, is said once (the next time there is an empty one before
#   it; a share full and empty by turns, an inbox, is known by that too). Only a warning: nothing is held, deleted or kept for
#   it - a share its user emptied looks the same
parts_net() {
    local n out="" names
    [[ -n "${TS:-}" ]] || return 0
    names="$(jq -r --arg u "$KOPIA_USER" --arg h "$KOPIA_HOST" --arg run "$TS" '
        [.[]? | select(.source.userName == $u and .source.host == $h and (.incompleteReason // "") == "" and (.rootEntry.summ.files | type) == "number")]
        | group_by(.source.path)[] | sort_by(.startTime // "") | select(length > 1)
        | select((.[-1].description // "" | tostring | endswith($run)) and .[-1].rootEntry.summ.files == 0 and all(.[:-1][]; .rootEntry.summ.files > 0))
        | .[-1].source.path | split("/")[-1] | select(test("[\u0000-\u001f]") | not)' 2>/dev/null)" || names=""
    while IFS= read -r n; do [[ -n "$n" ]] && out+="${out:+, }$n"; done <<<"$names"
    [[ -n "$out" ]] && warn_code source_now_empty "Without a single file in this backup, the one before had some: $out - meant so: nothing to do; else look where the files are, the earlier backups still have them" sources="$out"
    return 0
}

# parts_accept <key> (backup.sh --part-accept, behind the lock): «that's intended» - only for a part that is missing now.
#   A pool or disk: forgotten (it is noted again once files are found there); a dataset: accepted until it is mounted again
parts_accept() {
    local key="$1" tmp="$UB_STATE/.parts.json.$$" cur="" s
    local -a k=()
    # it is back, or nothing that is backed up needs it any more: the page's file says so from now on
    in_list "$key" "${PART_LIST[@]}" || { parts_held_write; jq -nc '{ok: false, why: "not_missing"}'; return 0; }
    if [[ "${PART_KIND[$key]}" == "ds" ]] && parts_place && [[ "$PT_KEY" == "$key" ]]; then jq -nc '{ok: false, why: "place"}'; return 0; fi
    if [[ "${PART_WHY[$key]}" == "unreadable" ]]; then jq -nc '{ok: false, why: "unreadable"}'; return 0; fi     # nobody means a read error
    [[ "$PM_STATE" == "ours" ]] && cur="$(jq -c 'select(type == "object" and .v == 1)' "$PARTS_FILE" 2>/dev/null)"
    [[ -n "$cur" ]] || cur="$(jq -nc --arg f "$PS_FLASH" --arg h "$PS_HW" --argjson t "$(date +%s)" '{v: 1, run: "", time: $t, sign: {flash: $f, hw: $h}, shares: {}, paths: {}, ds: {}, accepted: {}}')"
    if while IFS=$'\x1f' read -r s _; do if [[ -n "$s" ]]; then printf '%s\n' "$s"; fi; done <<<"${PART_IN[$key]}" \
        | jq -Rnc --argjson cur "$cur" --arg key "$key" --argjson now "$(date +%s)" '[inputs | select(length > 0)] as $sh
            | ($key | sub("^[a-z]+:"; "")) as $n | $cur
            | if ($key | startswith("ds:")) then .accepted[$key] = $now
              else .shares |= with_entries(.value.on |= ((. // {}) | del(.[$n])))
                 | .paths |= ((. // {}) | map_values(map(select(. != $n))) | with_entries(select(.value | length > 0)))
                 | reduce $sh[] as $s (.; .shares[$s] //= {on: {}}) end' >"$tmp" 2>/dev/null && [[ -s "$tmp" ]]; then
        chmod 600 "$tmp"; mv -f "$tmp" "$PARTS_FILE"
        k=(); for s in "${PART_LIST[@]}"; do [[ "$s" == "$key" ]] || k+=( "$s" ); done
        PART_LIST=( "${k[@]}" )
        parts_held_write
        jq -nc --arg k "$key" --arg n "${PART_NAME[$key]}" '{ok: true, key: $k, name: $n}'
    else
        rm -f "$tmp"; jq -nc '{ok: false, why: "write"}'
    fi
    return 0
}

# parts_relook (backup.sh --part-look) - the page's own look while something is held: what isn't missing any more goes out of
#   the page's file. Nothing new comes in (a run or the check says that), no notes written; of a sleeping disk only
#   inv_scan's names at its top, as every check
parts_relook() {
    local k n=0 was
    local -a l=() old=()
    was="$(stat -c '%i %Y' -- "$PARTS_HELD" 2>/dev/null)"
    mapfile -t old < <(jq -r '.held[]?.key | strings' "$PARTS_HELD" 2>/dev/null)
    (( ${#old[@]} )) || { jq -nc '{ok: true, held: 0, solved: 0}'; return 0; }
    inv_scan; docker_load; vm_load; parts_look
    for k in "${PART_LIST[@]}"; do in_list "$k" "${old[@]}" && l+=( "$k" ); done
    n=$(( ${#old[@]} - ${#l[@]} ))
    if (( n > 0 )); then
        # only now the lock, for the moment of writing: a run that starts meanwhile is never turned away by a look
        flock -n 9 || { jq -nc '{ok: false, why: "busy"}'; return 0; }
        [[ "$(stat -c '%i %Y' -- "$PARTS_HELD" 2>/dev/null)" == "$was" ]] || { jq -nc '{ok: false, why: "busy"}'; return 0; }
        PART_LIST=( "${l[@]}" )
        parts_held_write
    fi
    jq -nc --argjson h "${#l[@]}" --argjson n "$n" '{ok: true, held: $h, solved: $n}'
}

# parts_look_old - the same in the setup's plan and Apply, where CFG is the proposal being made: what is missing is asked of
#   the settings as they were at the start (OLD)
parts_look_old() {
    local k
    CFG=(); for k in "${!OLD[@]}"; do CFG[$k]="${OLD[$k]}"; done
    CFG_SECTIONS=( "${OLD_SECTIONS[@]}" )
    apply_settings
    parts_look
    _apply_P
}
# parts_setup_say - the setup's plan and Apply: what is missing is named; Apply keeps its entry, where it lay and its folders,
#   and confirms nothing
parts_setup_say() {
    local k
    for k in "${PART_LIST[@]}"; do
        wrn_as part_missing "Missing now: ${PART_NAME[$k]} - $(parts_names "$k") not backed up until it is back; their settings stay as they are" \
            part "${PART_NAME[$k]}" sources "$(parts_names "$k")"
    done
    return 0
}
# parts_render <share> -> 0 when Apply must write its id and locations as they were (a part of it is missing)
parts_render() { [[ -n "$(old "share|$1|id")$(old "share|$1|locations")" ]] && parts_share_away "$1"; }
