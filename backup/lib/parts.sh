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
# How the engine knows that a part was there: state/parts.json, written by every real run -
#   {v: 1, run, time,
#    shares: {<share>: {on: {<pool or disk>: {n: <entries at its top, -1: not looked>, g: <guid of its dataset, ''>,
#                                             id: <the pool's guid or the file system's UUID, ''>, s: [<some of its files>]}}}},
#    paths: {"<share>/<folder>": [<pool or disk>…]},              the folders of apps, VMs and the backup place
#    ds: {<guid>: {name, share, rel, on, empty?}},                the datasets that were mounted in the shares (on: the pool or
#                                                                 disk it is mounted into, when it is of another pool; empty: it
#                                                                 held no file of the share)
#    accepted: {"ds:<guid>": <time>,                              «that's intended» (backup.sh --part-accept)
#               "sub:<pool or disk>:<uuid>":                      … of a btrfs subvolume no snapshot can hold (common.sh unheld_ok):
#                  {time, users: [vm:…, app:…], later: […]}}}     who used it at the click, and who came later (then it no longer counts)
# One rule: what the last good run had at a place, by id, must be there tonight; else hold until it is back or the user clicks.
# «Had» is the same for pools, disks and datasets: a file of the share in it. A pool or disk loses its note only when it is
# mounted, awake, read without an error and has no file of the share - or by the click; a dataset that held none and is away
# now is a warning, not a hold. A dataset the notes don't know that carries the engine's snapshots (the first run after the
# update; a copy made with zfs send) is held like a noted one: a copy costs one click. Without notes: settings.ini's id and
# locations too. (2.87.3: the notes' «copies», a guess which saved that click, are gone; an old file's are read once: a copy
# 1.99.7 let through - its original mounted now, as 1.99.7 asked - is accepted as if clicked, said once in the log, and the
# notes are written without them.)
#
# Missing is, for a share that is backed up:
#   base:<name>  a noted pool or disk is not mounted, or can't be read - also when it was taken out of Unraid since -, or it is
#                another one of the same name (its id) without the noted files: one click says that it was meant so; or (1.99.6)
#                the noted pool's root dataset is still there but another dataset is mounted at the pool's place (why covered: a
#                whole-pool copy on top; the path shows it, also over the datasets mounted below) - no click, it is unmounted
#   ds:<guid>    a dataset that belongs into the share is not mounted (its key not loaded, not mounted, its pool - another one
#                than the share's - not imported) and was backed up before; or (1.99.6) the notes know it and it is mounted at its
#                place, but another dataset is mounted on top of it there (why covered): what the share shows isn't its content
# Never missing: a pool, disk or dataset that is there without the files (moved, deleted, emptied by the mover), a dataset
# that was destroyed or renamed, canmount=off, a mountpoint elsewhere, what the setup leaves out, a pool or disk without a
# file of the share. And a pool that was renamed: the share's dataset is mounted on another one (its guid). Files moved to
# another pool or disk and the old one taken out before a run saw it empty: held, one click - that some of them lie elsewhere
# proves nothing about the others (a mover stopped half-way, a restore going on look the same), and a wrong yes costs every
# good state.
# Nor a dataset the notes don't know at whose mount point another one is mounted that belongs there (PARTS_AT: a copy of the whole
# pool has the original's). One the notes know is never such a copy (1.99.6): a stale copy mounted at the share's place went up
# as the share, with the result «ok».
#
# The notes always count, also when the settings came to another server: there a missing pool is a rescue, the very moment the
# earlier states are needed. It costs one click per pool or disk the new server doesn't have.
###############################################################################

PARTS_FILE="$UB_STATE/parts.json"
PARTS_HELD="$UB_STATE/parts-held.json"      # what is held now, for the page: {v: 1, time, run, held: [{key, kind, why, name, accept, sources: […]}]}

# the memory (parts_load)
declare -gA PM_SHARE=() PM_ON=() PM_G=() PM_ID=() PM_S=() PM_PATH=() PM_DS=() PM_ACC=() PM_USE=() PM_LATER=() PM_HELD=() PM_EMPTY=()
declare -gA PM_COPY=()                      # (2.87.3) an older engine's «copies»: guid of the copy -> guid of its original (read once)
declare -gA PARTS_COPY_OK=()                # (2.87.3) ds:<guid> -> time: such a copy taken as clicked this run (parts_copy_was; kept over a parts_load)
PM_RUN=""                                   # the run that wrote it
PM_STATE="none"                             # none | ours (there are notes)
# what is missing (parts_look)
declare -ga PART_LIST=()                    # keys held, sorted
declare -gA PART_KIND=() PART_WHY=() PART_NAME=()   # key -> base|ds, gone|new|unreadable|locked|unmounted, pool/disk or dataset
declare -gA PART_IN=()                      # key -> lines "share<US>base<US>folder in the share ('' = all of it there)"
declare -gA PART_OK=()                      # key -> 1: missing, but accepted
declare -gA PART_DS=()                      # guid of every missing dataset (also one below another) -> name<US>share<US>folder<US>on
declare -gA PART_AWAY=()                    # dataset not mounted -> its mountpoint (every one: nothing is written below it, nothing thinned)
declare -gA PART_SHARE=() PART_ITEM=()      # share, app:<n>, vm:<n> held -> key
declare -gA PART_SRC=()                     # key -> lines: the names of what is held for it
declare -gA PART_PKG=()                     # app package folder -> key: stays as it was
declare -gA PART_EMPTY=()                   # guid of a noted dataset that held no file and is away -> name<US>share<US>folder<US>on: a warning
declare -gA PARTS_ON=()                     # datasets mounted now (parts_unmounted)
declare -gA PARTS_AT=()                     # mount points with the dataset they belong to mounted: nothing is missing there
declare -gA PARTS_LEFT=()                   # datasets not mounted whose mount point is one of those (a copy): nothing to wait for, nothing thinned
declare -gA PARTS_OUT=()                    # datasets not mounted that are nobody's loss: a VM's left out, what Mr. Restori put aside, one noted empty (parts_look; lib/files.sh)
declare -gA PARTS_NET_SAID=()               # sources parts_net named in this run
declare -gA PARTS_OVER=()                   # (1.99.6) a dataset the notes know, mounted at its place under another one -> that one (it is in PART_AWAY)
declare -gA PART_OVER=()                    # (1.99.6) key held as covered -> the dataset mounted on top (parts-held.json and the warning: over)

# parts_load -> the memory into PM_*; PM_STATE
PARTS_READ_JQ='
def str: type == "string" and (test("[\u0000-\u001f]") | not);
def num: type == "number";
select(type == "object" and .v == 1 and (.shares | type) == "object")
| (["H", (.run? // "" | tostring)] | join("\u001f")),
  (.shares | to_entries[] | select(.key | str) | .key as $s | (["S", $s] | join("\u001f")),
    (.value.on? // {} | objects | to_entries[] | select(.key | str) | .key as $b | .value | objects
      | (["B", $s, $b, (.n // -1 | tostring), (.g // "" | tostring), (.id // "" | tostring)] | join("\u001f")),
        (.s? // [] | arrays | .[] | select(str) | ["F", $s, $b, .] | join("\u001f")))),
  (.paths? // {} | objects | to_entries[] | select(.key | str) | .key as $p | .value | arrays | .[] | select(str) | ["P", $p, .] | join("\u001f")),
  (.ds? // {} | objects | to_entries[] | select((.key | test("^[0-9]+$")) and (.value | type) == "object" and (.value.name | str) and (.value.share | str) and (.value.rel | str))
    | ["D", .key, .value.name, .value.share, .value.rel, (.value.on? // "" | tostring)] | join("\u001f")),
  (.ds? // {} | objects | to_entries[] | select((.key | test("^[0-9]+$")) and (.value | type) == "object") | .key as $g | .value
    | (select(.held? == true) | ["W", $g] | join("\u001f")), (select(.empty? == true) | ["E", $g] | join("\u001f"))),
  (.accepted? // {} | objects | to_entries[] | select((.key | test("^ds:[0-9]+$")) and (.value | num)) | ["A", .key, (.value | floor | tostring)] | join("\u001f")),
  (.accepted? // {} | objects | to_entries[] | select((.key | test("^sub:[A-Za-z0-9._-]+:[0-9a-f][0-9a-f-]{31,35}$")) and (.value | type) == "object" and (.value.time | num)
      and (.value.users | type) == "array" and (.value.later | type) == "array" and all(.value.users[], .value.later[]; str))
    | ["A", .key, (.value.time | floor | tostring), (.value.users | join("\u001e")), (.value.later | join("\u001e"))] | join("\u001f")),
  (.copies? // {} | objects | to_entries[] | select((.key | test("^[0-9]+$")) and (.value | str) and (.value | test("^[0-9]+$"))) | ["C", .key, .value] | join("\u001f"))'
parts_load() {
    local t a b c d e out
    PM_SHARE=(); PM_ON=(); PM_G=(); PM_ID=(); PM_S=(); PM_PATH=(); PM_DS=(); PM_ACC=(); PM_USE=(); PM_LATER=(); PM_HELD=(); PM_EMPTY=(); PM_COPY=(); PM_STATE="none"; PM_RUN=""
    [[ -f "$PARTS_FILE" && ! -L "$PARTS_FILE" ]] || return 0
    out="$(jq -r "$PARTS_READ_JQ" "$PARTS_FILE" 2>/dev/null)" || out=""
    [[ -n "$out" ]] || return 0                 # not readable or of another version: as if there were none
    PM_STATE="ours"
    while IFS=$'\x1f' read -r t a b c d e; do
        case "$t" in
            H) PM_RUN="$a" ;;
            S) PM_SHARE[$a]=1 ;;
            B) PM_ON[$a$'\x1f'$b]="$c"; PM_G[$a$'\x1f'$b]="$d"; PM_ID[$a$'\x1f'$b]="$e" ;;
            F) PM_S[$a$'\x1f'$b]+="$c"$'\n' ;;
            P) PM_PATH[$a]+="$b"$'\n' ;;
            D) PM_DS[$a]="$b"$'\x1f'"$c"$'\x1f'"$d"$'\x1f'"$e" ;;
            A) PM_ACC[$a]="$b"; PM_USE[$a]="$c"; PM_LATER[$a]="$d" ;;
            W) PM_HELD[$a]=1 ;;
            E) PM_EMPTY[$a]=1 ;;
            C) PM_COPY[$a]="$b" ;;
        esac
    done <<<"$out"
    for a in "${!PARTS_COPY_OK[@]}"; do [[ -n "${PM_ACC[$a]:-}" ]] || PM_ACC[$a]="${PARTS_COPY_OK[$a]}"; done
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
# parts_here <share> <folder> -> 0 when a pool or disk that is here has something there (the page's own look wakes none)
parts_here() {
    local b
    for b in "${INV_BASES[@]}"; do
        [[ "${UB_MODE:-}" == "part_look" ]] && ub_base_sleeps "$b" && continue
        parts_filled "${INV_BASE_PATH[$b]}/$1${2:+/$2}" && return 0
    done
    return 1
}
# parts_read <base> <path in it> -> 0 when it can be read, or surely isn't there (never for a disk that gives errors)
parts_read() {
    local r="${INV_BASE_PATH[$1]}"
    if [[ -e "$r/$2" ]]; then r="$r/$2"; fi
    ls -A -- "$r" >/dev/null 2>&1
}
# parts_id <base> -> PID: what tells a pool or disk from another one of the same name ('' = not known): the ZFS pool's guid (its
#   topmost dataset's), else the file system's UUID. Asked of one that is awake only
declare -gA PARTS_ID=()
parts_id() {
    local src="${INV_BASE_SRC[$1]:-}"
    if [[ -z "${PARTS_ID[$1]+x}" ]]; then
        if [[ "${INV_BASE_FS[$1]:-}" == "zfs" ]]; then PARTS_ID[$1]="${ZDS_GUID[$src]:-}"
        else PARTS_ID[$1]="$(timeout 10 blkid -o value -s UUID -- "$src" 2>/dev/null)"; fi
        [[ "${PARTS_ID[$1]}" =~ ^[A-Za-z0-9-]+$ ]] || PARTS_ID[$1]=""
    fi
    PID="${PARTS_ID[$1]}"
}
# parts_new <share> <base> -> 0 when that is another pool or disk of the same name, not filled again: not every noted file is there
#   (some prove nothing, a restore may be going on)
parts_new() {
    local k="$1"$'\x1f'"$2" f
    [[ -n "${PM_ID[$k]:-}" ]] || return 1
    parts_id "$2"; [[ -n "$PID" && "$PID" != "${PM_ID[$k]}" ]] || return 1
    [[ -n "${PM_S[$k]:-}" ]] || { ! parts_filled "${INV_BASE_PATH[$2]}/$1"; return; }
    while IFS= read -r f; do
        [[ -z "$f" || -e "${INV_BASE_PATH[$2]}/$1/$f" || -L "${INV_BASE_PATH[$2]}/$1/$f" ]] || return 0
    done <<<"${PM_S[$k]}"
    return 1
}

# parts_base_covered <share> <base> -> 0 (1.99.6) when the noted pool's root dataset is still there, at the pool's place, but another
#   dataset is mounted there on top (a whole-pool copy mounted at /mnt/<pool>): what the pool's path shows is the other one's, also
#   where its own datasets are mounted below (hidden by it) - packages and dumps written there would go into the copy. The noted root
#   must be mounted there, under the other one: one that is only imported (zpool import -N: the old pool beside a new one of the same
#   name, or a copy noted while it was on top) covers nothing - that is another pool of the same name (parts_new), with its click
parts_base_covered() {
    local k="$1"$'\x1f'"$2" ds top="${INV_BASE_SRC[$2]:-}" hit=""
    [[ "${INV_BASE_FS[$2]:-}" == "zfs" && -n "${PM_ID[$k]:-}" && -n "$top" && "${ZDS_GUID[$top]:-}" != "${PM_ID[$k]}" ]] || return 1
    for ds in "${!ZDS_GUID[@]}"; do
        [[ "${ZDS_GUID[$ds]}" == "${PM_ID[$k]}" && "${ZDS_MP[$ds]:-}" == "${INV_BASE_PATH[$2]}" ]] && mounted_at "$ds" "${INV_BASE_PATH[$2]}" && { hit=1; break; }
    done
    [[ -n "$hit" ]]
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

# parts_unmounted -> PART_AWAY: every dataset with a place below /mnt that isn't mounted (the kernel's table; one zfs call, inv_scan's),
#   unless another one is mounted there that has this mount point too and the notes don't know it (PARTS_LEFT: a copy). Not for a tmpfs
#   or a bind of some folder there: below it the dataset's content still isn't there. (1.99.6) A dataset the notes know (or the share's
#   id in the settings) is never a copy left alone: not mounted, it is away; mounted at its place with another dataset on top of it
#   (zfs mount -O, a second pool's datasets mounted at boot), it is away too - what shows there isn't its content (PARTS_OVER). For
#   that every note counts, also one made only while it was held (W): only one under a dataset the notes know as backed up is
#   the copy below the original, not away
parts_unmounted() {
    local i ds g s top
    local -A known=() noted=()
    PART_AWAY=(); PARTS_ON=(); PARTS_AT=(); PARTS_LEFT=(); PARTS_OVER=()
    (( ${#ZDS_MP[@]} )) || return 0
    for g in "${!PM_DS[@]}"; do noted[$g]=1; [[ -n "${PM_HELD[$g]:-}" ]] || known[$g]=1; done      # noted only while held: never backed up
    while IFS= read -r s; do
        [[ -n "$s" ]] || continue
        g="$(parts_cfg "share|$s|id")"; [[ "$g" =~ ^zfs:[0-9]+$ ]] && { known[${g#zfs:}]=1; noted[${g#zfs:}]=1; }
    done < <(cfg_names share 2>/dev/null)
    for i in "${!MT_SOURCE[@]}"; do [[ "${MT_FSTYPE[$i]}" == "zfs" ]] && PARTS_ON[${MT_SOURCE[$i]}]=1; done
    for ds in "${!ZDS_MP[@]}"; do [[ "${ZDS_MP[$ds]}" == "$UB_MNT"/* ]] && mounted_at "$ds" "${ZDS_MP[$ds]}" && PARTS_AT[${ZDS_MP[$ds]}]=1; done
    for ds in "${!ZDS_MP[@]}"; do
        [[ "${ZDS_MP[$ds]}" == "$UB_MNT"/* && "${ZDS_CAN[$ds]}" != "off" ]] || continue
        g="${ZDS_GUID[$ds]:-x}"
        if [[ -n "${PARTS_ON[$ds]:-}" ]]; then
            [[ -n "${noted[$g]:-}" ]] && mounted_at "$ds" "${ZDS_MP[$ds]}" || continue
            top="${MT_SET[${ZDS_MP[$ds]}]:-}"
            [[ -n "$top" && "${MT_FSTYPE[$top]}" == "zfs" && "${MT_SOURCE[$top]}" != "$ds" ]] || continue
            [[ -z "${known[$g]:-}" && -n "${known[${ZDS_GUID[${MT_SOURCE[$top]}]:-x}]:-}" ]] && continue
            PART_AWAY[$ds]="${ZDS_MP[$ds]}"; PARTS_OVER[$ds]="${MT_SOURCE[$top]}"
        elif [[ -n "${PARTS_AT[${ZDS_MP[$ds]}]:-}" && -z "${known[$g]:-}" ]]; then PARTS_LEFT[$ds]=1
        else PART_AWAY[$ds]="${ZDS_MP[$ds]}"; fi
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
    local n mp can
    local -A ZDS_MP=() ZDS_CAN=()        # parts_unmounted's, only here: no inventory yet
    [[ -e "$UB_SETTINGS" || "$UB_DATA" != "$UB_MNT"/* ]] && return 1
    command -v zfs >/dev/null 2>&1 || return 1
    mounts_load
    while IFS=$'\t' read -r n mp can; do [[ -n "$n" ]] && { ZDS_MP[$n]="$mp"; ZDS_CAN[$n]="$can"; }; done < <(zfs list -H -t filesystem -o name,mountpoint,canmount 2>/dev/null)
    parts_unmounted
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
parts_add() { # parts_add <key> <kind> <why> <name> <share> <base> <folder>
    [[ -n "${PART_KIND[$1]:-}" ]] || { PART_KIND[$1]="$2"; PART_WHY[$1]="$3"; PART_NAME[$1]="$4"; }
    PART_IN[$1]+="$5"$'\x1f'"$6"$'\x1f'"$7"$'\n'
}

# parts_vm_off (parts_look's own: s, b, rel, off, offds, vmon) -> 0 when it is the folder of a VM that isn't backed up, or lies inside a
#   dataset that is (a plain folder holds nothing back: what is in it is backed up as ever) - and no VM that is has a disk in it
parts_vm_off() {
    local f="$rel" x p
    for x in "${vmon[@]}"; do [[ "$x" == "$s/$rel/"* ]] && return 1; done
    while [[ -n "$f" ]]; do
        p="${INV_BASE_PATH[$b]}/$s/$f"
        [[ ( -n "${off[$p]:-}" || -n "${off[$UB_MNT/user/$s/$f]:-}" ) && ( "$f" == "$rel" || -n "${offds[$p]:-}" ) ]] && return 0
        [[ "$f" == */* ]] && f="${f%/*}" || f=""
    done
    return 1
}
# parts_look - after inv_scan (docker_load, vm_load): what is missing (PART_*), and the inventory put right - a share whose
#   own dataset isn't mounted doesn't lie in the empty folder that shows there, one wholly away stays a share. Reads only;
#   in a normal night one jq call and one find
parts_look() {
    local s b k ds l p g id src why t n f sh rel top cover own on
    local -a paths=() excl=() locs=() keys=() vmon=()
    local -A cand=() off=() offds=() md=() dg=() have=() pool=()
    PART_LIST=(); PART_KIND=(); PART_WHY=(); PART_NAME=(); PART_IN=(); PART_OK=(); PART_DS=(); PART_SHARE=(); PART_ITEM=(); PART_SRC=(); PART_PKG=(); PART_OVER=()
    PART_EMPTY=(); PARTS_ID=(); PARTS_OUT=()
    parts_load
    parts_unmounted
    while IFS= read -r s; do [[ -n "$s" ]] && share_name_ok "$s" && md[$s]="$(share_mode "$s")"; done < <(cfg_names share)

    # --- pools and disks
    for k in "${!PM_ON[@]}"; do
        s="${k%$'\x1f'*}"; b="${k#*$'\x1f'}"
        [[ "${md[$s]:-off}" != "off" ]] || continue
        if [[ -z "${INV_BASE_PATH[$b]:-}" ]]; then
            parts_renamed "$s" "$b" || parts_add "base:$b" base "$(parts_why "$b")" "$b" "$s" "$b" ""
        elif ! ub_base_sleeps "$b"; then
            if parts_base_covered "$s" "$b"; then parts_add "base:$b" base covered "$b" "$s" "$b" ""; PART_OVER[base:$b]="${INV_BASE_SRC[$b]}"
            elif parts_new "$s" "$b"; then parts_add "base:$b" base new "$b" "$s" "$b" ""; else paths+=( "${INV_BASE_PATH[$b]}/$s" ); fi
        fi
    done
    if (( ${#paths[@]} )) && ! find "${paths[@]}" -maxdepth 0 -empty >/dev/null 2>&1; then
        for p in "${paths[@]}"; do
            parts_split "$p"; s="$PR_S"; b="$PR_B"
            parts_unreadable "$s" "$b" && parts_add "base:$b" base unreadable "$b" "$s" "$b" ""
        done
    fi
    # no notes of the share (the first run after the update): where settings.ini says it lay
    for s in "${!md[@]}"; do
        [[ -z "${PM_SHARE[$s]:-}" && "${md[$s]}" != "off" ]] || continue
        IFS=',' read -r -a locs <<<"$(parts_cfg "share|$s|locations")"
        for b in "${locs[@]}"; do
            b="${b//[[:space:]]/}"
            [[ "$b" =~ ^[A-Za-z0-9._-]+$ && -z "${INV_BASE_PATH[$b]:-}" ]] && parts_assigned "$b" && parts_add "base:$b" base "$(parts_why "$b")" "$b" "$s" "$b" ""
        done
    done

    # --- datasets not mounted: here, or noted and of a pool that isn't imported (one whose pool is here was destroyed)
    for ds in "${!ZDS_GUID[@]}"; do have[${ZDS_GUID[$ds]:-x}]=1; pool[${ds%%/*}]=1; done
    for g in "${!PM_DS[@]}"; do
        IFS=$'\x1f' read -r ds s rel on <<<"${PM_DS[$g]}"
        [[ -n "$on" && -n "${INV_BASE_PATH[$on]:-}" && -z "${have[$g]:-}" && -z "${pool[${ds%%/*}]:-}" ]] || continue
        p="${INV_BASE_PATH[$on]}/$s${rel:+/$rel}"
        [[ -n "${PARTS_AT[$p]:-}" ]] || { PART_AWAY[$ds]="$p"; dg[$ds]="$g"; }
    done
    if (( ${#PART_AWAY[@]} )); then
        for n in "${VM_NAMES[@]}"; do            # a VM left out of the snapshots: its folder, and what is inside, is nobody's loss
            [[ "$(vm_mode "$n")" == "off" ]] && k=1 || k=""
            while IFS='|' read -r t src _; do
                [[ -n "$src" ]] && parts_split "$src" || continue
                if [[ -n "$k" ]]; then off[${src%/*}]=1; else vmon+=( "$PR_S/$PR_R" ); fi
            done <<<"${VM_DISKS[$n]:-}"
            [[ -n "$k" ]] && while IFS= read -r ds; do [[ -n "$ds" && -n "${ZDS_MP[$ds]:-}" ]] && { off[${ZDS_MP[$ds]}]=1; offds[${ZDS_MP[$ds]}]=1; }; done <<<"${VM_OWN_DS[$n]:-}"
        done
        for ds in "${!PART_AWAY[@]}"; do offds[${PART_AWAY[$ds]}]=1; done       # not mounted: nobody knows whose it is
        for ds in "${!PART_AWAY[@]}"; do
            parts_split "${PART_AWAY[$ds]}" || continue
            s="$PR_S"; b="$PR_B"; rel="$PR_R"
            [[ -n "${INV_BASE_PATH[$b]:-}" && "${md[$s]:-off}" != "off" ]] || continue
            ub_prune_own "$ds" || continue       # a partner's copy here, the storeroom
            [[ "/$ds/" =~ \.(aside|putback)-[0-9]{8}-[0-9]{6}/ ]] && { PARTS_OUT[$ds]=1; continue; }       # what Mr. Restori put aside
            mapfile -t excl < <(cfg_list "share|$s|exclude_dataset")
            in_list "$ds" "${excl[@]}" || _parent_excluded "$ds" "${excl[@]}" && continue
            parts_vm_off && { PARTS_OUT[$ds]=1; continue; }
            g="${dg[$ds]:-${ZDS_GUID[$ds]:-}}"; [[ "$g" =~ ^[0-9]+$ ]] || continue
            # backed up before? the memory, the share's id, or a snapshot of the engine's on it (also a copy made with zfs send: one click)
            if [[ -z "${PM_DS[$g]:-}" && "$(parts_cfg "share|$s|id")" != "zfs:$g" ]]; then
                own="$(zfs list -H -t snapshot -o name -d 1 "$ds" 2>/dev/null | snap_filter)"
                [[ -n "$own" ]] || continue
            fi
            # it held no file of the share at the last note: nothing of it is lost - a warning, not a hold
            [[ -n "${PM_EMPTY[$g]:-}" ]] && { PARTS_OUT[$ds]=1; PART_EMPTY[$g]="$ds"$'\x1f'"$s"$'\x1f'"$rel"$'\x1f'"${PM_DS[$g]##*$'\x1f'}"; continue; }
            cand[$ds]="$s"$'\x1f'"$b"$'\x1f'"$rel"$'\x1f'"$g"
            on=""; [[ -n "${dg[$ds]:-}" || "${ds%%/*}" != "${INV_BASE_SRC[$b]%%/*}" ]] && on="$b"
            PART_DS[$g]="$ds"$'\x1f'"$s"$'\x1f'"$rel"$'\x1f'"$on"
        done
        for ds in "${!cand[@]}"; do
            p="${PART_AWAY[$ds]}"; top=1         # the upmost one is enough
            for k in "${!cand[@]}"; do [[ "$p" == "${PART_AWAY[$k]}/"* ]] && { top=0; break; }; done
            (( top )) || continue
            IFS=$'\x1f' read -r s b rel g <<<"${cand[$ds]}"
            k="ds:$g"
            parts_copy_was "$ds" "$g"
            [[ -n "${PM_ACC[$k]:-}" ]] && PART_OK[$k]=1
            why=unmounted; [[ "${ZDS_KEY[$ds]:-}" == "unavailable" ]] && why=locked; [[ -n "${dg[$ds]:-}" ]] && why=gone
            [[ -n "${PARTS_OVER[$ds]:-}" ]] && { why=covered; PART_OVER[$k]="${PARTS_OVER[$ds]}"; }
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
            # never when something is mounted there, nor once accepted when files lie there: that is the share now, else it would be in no plan
            [[ "${PART_KIND[$k]}" == "ds" && -z "$rel" && -z "${MT_SET[${INV_BASE_PATH[$b]}/$s]+x}" ]] \
                && { [[ -z "${PART_OK[$k]:-}" ]] || ! parts_instead "$s" "$b"; } && parts_unlist "$s" "$b"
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
            # a folder in the share that its own source doesn't hold (left out by a rule, an app's or VM's own): not the share. 2.93: the same on
            # an unencrypted USB disk and every other target (copies_any), also without «main»
            if [[ -n "$rel" && "${md[$s]:-}" == "kopia" ]] && copies_any; then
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

# parts_copy_was <dataset> <guid>  - (2.87.3, interaction review 6) a copy made with zfs send that 1.99.7's guess let through
#   (its notes' «copies», while the original was mounted) is accepted as if clicked on the first run that reads those notes:
#   no new hold after the update. Only while its original is mounted now - else 1.99.7 held it too. Said once in the log (a
#   real run writes the notes without «copies»); the yes then lasts as any click's, until the copy is mounted or destroyed.
parts_copy_was() {
    local ds="$1" g="$2" o e
    o="${PM_COPY[$g]:-}"
    [[ -n "$o" && -z "${PM_ACC[ds:$g]:-}" && -z "${PM_DS[$g]:-}" ]] || return 0
    for e in "${!PARTS_ON[@]}"; do
        [[ "${ZDS_GUID[$e]:-}" == "$o" ]] || continue
        PM_ACC[ds:$g]="$(date +%s)"; PARTS_COPY_OK[ds:$g]="${PM_ACC[ds:$g]}"
        [[ "${UB_MODE:-}" == "backup" && "${DRY:-0}" != "1" ]] \
            && log "  The dataset $ds is a copy of $e made with zfs send, which an older version let through without a click - taken as «That's intended…» (said once)"
        return 0
    done
    return 0
}

# parts_instead <share> <base> -> 0 when files lie in the folder at whose place the share's dataset isn't mounted; not known counts as yes.
#   A pool that sleeps is asked only by a run that wakes it anyway
parts_instead() {
    ub_base_sleeps "$2" && { [[ "${UB_MODE:-}" != "backup" ]] || parts_skip "$2"; } && return 0
    parts_files "$1" "$2"
    (( $? != 1 ))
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
#   accepted; only that one with a key): PT_KEY. Known from the noted paths; a folder not noted may have lain there (what
#   another pool has of it now can be what an app made anew), so it counts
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
            [[ -z "$known" ]] || grep -Fxq -- "$b" <<<"$known" || continue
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
    local copy=" Is it a copy or not needed? Click «That's intended…» on Mr. Backupsy's page."
    [[ "${PART_KIND[$1]}" == "ds" ]] && parts_place && [[ "$PT_KEY" == "$1" ]] && copy=""       # no click for the backup place's own (parts_held_write)
    case "${PART_WHY[$1]}" in
        locked)     t="The encrypted dataset $n is locked, its content can't be read. So not backed up: $of. The earlier backups stay. Unlock it, and the next backup goes on by itself.$copy" ;;
        unmounted)  t="The dataset $n is not mounted, its content isn't there. So not backed up: $of. The earlier backups stay. Mount it, and the next backup goes on by itself.$copy" ;;
        covered)    if [[ "${PART_KIND[$1]}" == "base" ]]; then
                        t="Another dataset, ${PART_OVER[$1]:-}, is mounted at the place of the pool $n (${INV_BASE_PATH[$n]:-}): what shows there isn't the pool's content. So not backed up: $of. The earlier backups stay. Unmount the one on top, and the next backup goes on by itself."
                    else t="Another dataset, ${PART_OVER[$1]:-}, is mounted over the dataset $n, at its place: what shows there isn't its content. So not backed up: $of. The earlier backups stay. Unmount the one on top, and the next backup goes on by itself.${copy:+ Is the one on top meant to be backed up instead? Click «That's intended…» on Mr. Backupsy's page.}"; fi ;;
        unreadable) t="$n is there but can't be read. So not backed up: $of. The earlier backups stay. Look at it on Unraid's page Main. Once it can be read again, the next backup goes on by itself." ;;
        new)        t="$n is another one than before, and not all files are on it that were on the old one, of: $of. So they aren't backed up; the earlier backups stay. Bring the files back onto $n, and the next backup goes on by itself. If you don't need them there any more, say so on Mr. Backupsy's page («That's intended…»)." ;;
        *)          t="$n is missing, and files of these were on it: $of. So they aren't backed up; the earlier backups stay. Once $n is back, the next backup goes on by itself. Not coming back (removed, renamed, a new server)? Bring back first what you still need of it, then say so on Mr. Backupsy's page («That's intended…»)." ;;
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
    [[ "${PART_KIND[$PT_KEY]}" == "ds" || "${PART_WHY[$PT_KEY]}" == "covered" ]] && return 0      # covered: writing there fills the copy
    ! parts_here "$DUMPS_SHARE" "$(dumps_rel)"               # the place's pool is woken by every run
}

# parts_held_write - state/parts-held.json for the page; none held: no file
parts_held_write() {
    local tmp="$UB_STATE/.parts-held.json.$$" k n place=""
    (( ${#PART_LIST[@]} )) || { rm -f "$PARTS_HELD"; return 0; }
    parts_place && place="$PT_KEY"
    if { for k in "${PART_LIST[@]}"; do
             printf 'K\x1f%s\x1f%s\x1f%s\x1f%s\x1f%s\x1f%s\n' "$k" "${PART_KIND[$k]}" "${PART_WHY[$k]}" "${PART_NAME[$k]}" \
                 "$([[ "${PART_WHY[$k]}" == "unreadable" || ( "$k" == "$place" && "${PART_KIND[$k]}" == "ds" ) || ( "${PART_WHY[$k]}" == "covered" && "${PART_KIND[$k]}" == "base" ) ]] && echo no || echo yes)" \
                 "${PART_OVER[$k]:-}"
             while IFS= read -r n; do if [[ -n "$n" ]]; then printf 'N\x1f%s\n' "$n"; fi; done <<<"${PART_SRC[$k]:-}"
             for n in "${!PART_SHARE[@]}"; do if [[ "${PART_SHARE[$n]}" == "$k" ]]; then printf 'R\x1fshare:%s\n' "$n"; fi; done
             for n in "${!PART_ITEM[@]}"; do if [[ "${PART_ITEM[$n]}" == "$k" ]]; then printf 'R\x1f%s\n' "$n"; fi; done
         done; } | jq -Rnc --argjson time "$(date +%s)" --arg run "${TS:-}" '
            reduce (inputs | split("\u001f")) as $l ({v: 1, time: $time, run: $run, held: []};
              if $l[0] == "K" then .held += [{key: $l[1], kind: $l[2], why: $l[3], name: $l[4], accept: ($l[5] == "yes"), sources: [], rows: []}
                  + (if ($l[6] // "") != "" then {over: $l[6]} else {} end)]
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
        if [[ -n "${PART_OVER[$k]:-}" ]]; then
            err_code "part_${PART_WHY[$k]}" "$(parts_text "$k")" sources="$(parts_names "$k")" part="${PART_NAME[$k]}" key="$k" over="${PART_OVER[$k]}"
        else err_code "part_${PART_WHY[$k]}" "$(parts_text "$k")" sources="$(parts_names "$k")" part="${PART_NAME[$k]}" key="$k"; fi
    done
    for k in "${!PART_OK[@]}"; do log "  ${PART_NAME[$k]} is not mounted - you said that's intended: the backup goes on without it (until a run finds it mounted)"; done
    for k in "${!PART_EMPTY[@]}"; do
        IFS=$'\x1f' read -r n s _ <<<"${PART_EMPTY[$k]}"
        warn_code part_empty_away "The dataset $n isn't there (not mounted, locked or covered); at the last backup it held no file of $s, so $s goes on without it. Files put into it since aren't in this backup: mount or unlock it" \
            part="$n" sources="$s"
    done
    if [[ "${DRY:-0}" != "1" ]] && [[ "${UB_MODE:-}" == "backup" || "${UB_MODE:-}" == "check" ]]; then parts_held_write; fi
    if [[ "${UB_MODE:-}" == "backup" ]] && parts_place && [[ -n "${PART_OVER[$PT_KEY]:-}" ]]; then
        die_code place_part_covered "The backup place '$DUMPS_SHARE' isn't there: another dataset, ${PART_OVER[$PT_KEY]}, is mounted over ${PART_NAME[$PT_KEY]} at its place - nothing was stopped, nothing backed up. Unmount the one on top, then start the run again" \
            share="$DUMPS_SHARE" part="${PART_NAME[$PT_KEY]}" over="${PART_OVER[$PT_KEY]}"
    fi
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

# parts_keep -> PK_DS (datasets), PK_BASE (btrfs pools and disks) whose snapshots stay this run: everything of a share a part of
#   which is held - the part that is here may have what the mover took to the other one since. btrfs snapshots hold a whole disk
declare -gA PK_DS=() PK_BASE=()
parts_keep() {
    local k s b m ds
    PK_DS=(); PK_BASE=()
    for k in "${PART_LIST[@]}"; do
        while IFS=$'\x1f' read -r s _; do
            [[ -n "$s" ]] || continue
            while IFS='|' read -r b m ds _; do
                case "$m" in zfs) PK_DS[$ds]=1 ;; btrfs) PK_BASE[$b]=1 ;; esac
            done <<<"${INV_LOCS[$s]:-}"
            while IFS='|' read -r _ ds _; do [[ -n "$ds" ]] && PK_DS[$ds]=1; done <<<"${INV_CHILDREN[$s]:-}"
        done <<<"${PART_IN[$k]}"
    done
    for ds in "${!PART_AWAY[@]}" "${!PARTS_LEFT[@]}"; do PK_DS[$ds]=1; done      # not mounted: no new snapshot, the old ones stay
    return 0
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
# parts_files <share> <base> -> 0: files of the share lie there (PN entries at its top; nothing the engine writes itself counts),
#   1: surely none, 2: not known (an error, too slow). Looks only at that pool or disk
parts_files() {
    local p="${INV_BASE_PATH[$2]}/$1" x
    local -a all=()
    PN=0
    [[ -d "$p" ]] || { parts_read "$2" "$1" && return 1; return 2; }
    mapfile -d '' -t all < <(find "$p" -mindepth 1 -maxdepth 1 -printf '%f\0' 2>/dev/null)
    wait $! || return 2
    for x in "${all[@]}"; do
        [[ "$x" == .zfs || "$x" == lost+found || "$x" == "$UB_INSIDE_DIR"* ]] || ub_storeroom "$x" || PN=$((PN+1))
    done
    (( PN > 0 )) || return 1
    parts_any "$p"
}
# parts_any <folder> -> 0: a file lies in it (or below), 1: surely none, 2: not known. Nothing the engine writes itself counts; never
#   a look into .zfs (it would mount snapshots)
parts_any() {
    local x rc
    x="$(timeout 20 find "$1" \( -name .zfs -o -name "$UB_INSIDE_DIR*" \) -prune -o -type f -print -quit 2>/dev/null)"; rc=$?
    [[ -n "$x" ]] && return 0
    (( rc == 0 )) && return 1
    return 2
}
# parts_some <folder> [how many] -> PS: up to 8 of its files, spread over its folders: those with more than one entry share the number,
#   and of each the last by name is among them (a restore that goes on in the order of the names has that one last). Only names,
#   no command, at most 12 levels down
parts_some() {
    PS=(); PS_TOP="$1"
    local nullglob=0; shopt -q nullglob && nullglob=1
    shopt -s nullglob; _parts_some "$1" "${2:-8}" 0; (( nullglob )) || shopt -u nullglob
    return 0
}
_parts_some() { # <folder> <how many> <level>
    local x i k n="$2" m
    local -a e=( "$1"/* )
    m=${#e[@]}
    (( m && $3 < 12 )) || return 0
    if (( m <= n )); then k=$m; else k=$n; fi
    for (( i = 0; i < k; i++ )); do
        if (( m <= n )); then x="${e[i]}"; elif (( k == 1 )); then x="${e[m - 1]}"; else x="${e[i * (m - 1) / (k - 1)]}"; fi
        if [[ -d "$x" && ! -L "$x" ]]; then _parts_some "$x" $(( n / k + (i >= k - n % k ? 1 : 0) )) $(( $3 + 1 ))
        elif [[ -f "$x" && "$x" != *[[:cntrl:]]* ]]; then PS+=( "${x#"$PS_TOP"/}" ); fi
    done
}

# parts_remember - state/parts.json from what is here now (a real run, after the snapshots and the restart; again at its
#   end when a disk slept the first time and Kopia has read it since). The kernel's table is read anew: a pool, disk or dataset
#   that dropped out since the inventory keeps its note, like what is held, what sleeps and what gives an error
declare -gA PARTS_SLEPT=()
# PARTS_STORE (2.87.4, parts_prev_other; once per run, before the notes are written anew): does a pool or disk the last run's
#   notes name lie here now, by its id - yes: the server that ran before is this one (a new stick, a new licence, new hardware
#   around the same disks); no: none of them (the data folder came back on another server); '' not known (no id noted, one sleeps)
parts_store_look() {
    local k b id x known="" sleeps=""
    [[ -z "${PARTS_STORE+x}" ]] || return 0
    PARTS_STORE=""
    for k in "${!PM_ID[@]}"; do
        id="${PM_ID[$k]}"; [[ -n "$id" ]] || continue
        known=1
        for b in "${INV_BASES[@]}"; do
            if [[ "${INV_BASE_FS[$b]:-}" != "zfs" ]] && ub_base_asleep "$b"; then sleeps=1; continue; fi
            parts_id "$b"; [[ "$PID" == "$id" ]] && { PARTS_STORE="yes"; return 0; }
        done
    done
    [[ -n "$known" && -z "$sleeps" ]] && PARTS_STORE="no"
    return 0
}
parts_remember() {
    local s b m ds sub k c l g mp src r x t n f on rc tmp="$UB_STATE/.parts.json.$$"
    local -A slept=() held=() path=() old=() here=() mnt=() loc=() have=()
    local -a lines=()
    parts_load
    parts_store_look
    mounts_load
    for x in "${!MT_SOURCE[@]}"; do [[ "${MT_FSTYPE[$x]}" == "zfs" ]] && mnt[${MT_SOURCE[$x]}]=1; done
    for b in "${INV_BASES[@]}"; do
        x="${MT_SET[${INV_BASE_PATH[$b]}]:-}"
        [[ -n "$x" && "${MT_SOURCE[$x]}" == "${INV_BASE_SRC[$b]}" ]] && here[$b]=1
        ub_base_asleep "$b" && slept[$b]=1
    done
    for k in "${PART_LIST[@]}"; do
        while IFS=$'\x1f' read -r s b r; do [[ -n "$s" && -z "$r" ]] && held[$s$'\x1f'$b]=1; done <<<"${PART_IN[$k]}"
    done
    note_old() { # <share> <base> - as it was noted; never noted: only that something of it may lie there
        local k="$1"$'\x1f'"$2" f
        lines+=( "B"$'\x1f'"$k"$'\x1f'"${PM_ON[$k]:--1}"$'\x1f'"${PM_G[$k]:-}"$'\x1f'"${PM_ID[$k]:-}" )
        while IFS= read -r f; do [[ -n "$f" ]] && lines+=( "F"$'\x1f'"$k"$'\x1f'"$f" ); done <<<"${PM_S[$k]:-}"
    }
    note_ds() { # <dataset> <share> <folder> <pool or disk it is mounted into>
        local on="" g="${ZDS_GUID[$1]:-}" x y e="${PM_EMPTY[${ZDS_GUID[$1]:-x}]:-}"
        [[ "$g" =~ ^[0-9]+$ ]] || return 0
        # (1.99.6) never backed up there, so never a part of the share: one whose place another dataset holds (on top of it, or
        # mounted there while it isn't: a copy beside the original), and one mounted at the place of a dataset that is held
        # (covered, or not mounted with this one there) - unless the user said that's intended. What is held stays noted below
        x="${MT_SET[${ZDS_MP[$1]:-}]:-}"
        [[ -n "$x" && "${MT_FSTYPE[$x]}" == "zfs" && "${MT_SOURCE[$x]}" != "$1" ]] && return 0
        for x in "${!PART_AWAY[@]}"; do
            [[ "$x" != "$1" && "${PART_AWAY[$x]}" == "${ZDS_MP[$1]:-}" ]] || continue
            y="${ZDS_GUID[$x]:-x}"; [[ -n "${PART_DS[$y]:-}" && -z "${PART_OK[ds:$y]:-}" ]] && return 0
        done
        [[ "${1%%/*}" == "${INV_BASE_SRC[$4]%%/*}" ]] || on="$4"
        # (2.87.3) did it hold a file of the share? the same rule as for a pool or disk; one that can't be looked at now (not
        # mounted at its place, asleep) keeps what was noted - never noted: as if it did
        x="${MT_SET[${ZDS_MP[$1]:-}]:-}"
        if [[ -n "$x" && "${MT_SOURCE[$x]}" == "$1" && -z "${slept[$4]:-}" ]] && { [[ -z "$on" ]] || ! ub_base_asleep "${1%%/*}"; }; then
            e=""; parts_any "${ZDS_MP[$1]}" || { (( $? == 1 )) && e=1; }
        fi
        lines+=( "D"$'\x1f'"$g"$'\x1f'"$1"$'\x1f'"$2"$'\x1f'"$3"$'\x1f'"$on" )
        [[ -n "$e" ]] && lines+=( "E"$'\x1f'"$g" )
        return 0
    }
    while IFS= read -r s; do
        [[ -n "$s" && "$(share_mode "$s")" != "off" ]] && share_name_ok "$s" || continue
        in_list "$s" "${PLAN_DELETED[@]}" && continue
        lines+=( "S"$'\x1f'"$s" )
        # where it lies, where it was noted, where something of it is held
        loc=()
        for k in "${!PM_ON[@]}" "${!held[@]}"; do [[ "${k%%$'\x1f'*}" == "$s" ]] && loc[${k#*$'\x1f'}]="-"; done
        while IFS='|' read -r b m ds sub; do
            [[ -n "$b" ]] || continue
            loc[$b]="-"; [[ "$m" == "zfs" && -z "$sub" ]] && loc[$b]="$ds"
        done <<<"${INV_LOCS[$s]:-}"
        for b in "${!loc[@]}"; do
            ds="${loc[$b]}"; g=""
            [[ "$ds" != "-" ]] && { g="${ZDS_GUID[$ds]:-}"; note_ds "$ds" "$s" "" "$b"; }
            if [[ -n "${held[$s$'\x1f'$b]:-}" ]]; then note_old "$s" "$b"; continue; fi
            [[ -n "${INV_BASE_PATH[$b]:-}" ]] || continue            # not here and not held: the pool was renamed
            if [[ -z "${here[$b]:-}" || -n "${slept[$b]:-}" || ( "$ds" != "-" && -z "${mnt[$ds]:-}" ) ]]; then note_old "$s" "$b"; continue; fi
            parts_files "$s" "$b"; rc=$?
            case "$rc" in
                0) parts_id "$b"; parts_some "${INV_BASE_PATH[$b]}/$s"
                   lines+=( "B"$'\x1f'"$s"$'\x1f'"$b"$'\x1f'"$PN"$'\x1f'"$g"$'\x1f'"$PID" )
                   for x in "${PS[@]}"; do lines+=( "F"$'\x1f'"$s"$'\x1f'"$b"$'\x1f'"$x" ); done ;;
                2) note_old "$s" "$b" ;;
            esac
        done
        while IFS='|' read -r b ds mp; do
            [[ -n "$ds" ]] && note_ds "$ds" "$s" "${mp#"${INV_BASE_PATH[$b]}/$s/"}" "$b"
        done < <(plan_children "$s")
    done < <(cfg_names share)
    for g in "${!PART_DS[@]}"; do
        lines+=( "D"$'\x1f'"$g"$'\x1f'"${PART_DS[$g]}" )
        # (1.99.6) noted first while held, never backed up since: «held» - a note of it doesn't make it a dataset the share had
        [[ -z "${PM_DS[$g]:-}" || -n "${PM_HELD[$g]:-}" ]] && lines+=( "W"$'\x1f'"$g" )
    done
    # «that's intended» for a dataset (2.87.3, audit F3): kept while it is there and not mounted at its place (also below another
    # one that isn't, or covered) or while its pool isn't imported - with its note; gone once a run sees it mounted at its place, or
    # destroyed while its pool is imported
    local -A gds=()
    for ds in "${!ZDS_GUID[@]}"; do gds[${ZDS_GUID[$ds]}]="$ds"; have[${ds%%/*}]=1; done
    for k in "${!PM_ACC[@]}"; do
        [[ "$k" == ds:* ]] || continue
        g="${k#ds:}"; ds="${gds[$g]:-}"
        if [[ -n "$ds" ]]; then [[ -n "${mnt[$ds]:-}" && -z "${PART_AWAY[$ds]:-}" ]] && continue
        else IFS=$'\x1f' read -r ds _ <<<"${PM_DS[$g]:-}"; [[ -z "$ds" || -n "${have[${ds%%/*}]:-}" ]] && continue; fi
        lines+=( "A"$'\x1f'"$k"$'\x1f'"${PM_ACC[$k]}" )
        [[ -n "${PART_DS[$g]:-}" || -z "${PM_DS[$g]:-}" ]] && continue
        lines=( "D"$'\x1f'"$g"$'\x1f'"${PM_DS[$g]}" "${lines[@]}" ); [[ -n "${PM_HELD[$g]:-}" ]] && lines+=( "W"$'\x1f'"$g" )
    done
    for g in "${!PART_EMPTY[@]}"; do lines+=( "D"$'\x1f'"$g"$'\x1f'"${PART_EMPTY[$g]}" "E"$'\x1f'"$g" ); done     # away, empty when noted: stays so
    # a folder no snapshot can hold, said to be intended: until it is taken back (its uuid never comes again); with those who use
    # it now and weren't there at the click
    for x in "${UNHELD[@]}"; do
        IFS=$'\x1f' read -r _ b _ _ _ g r <<<"$x"
        unheld_ok "$b" "$g" "$r" || { [[ -n "$ULATER" ]] && PM_LATER[$UK]="$ULATER"; }
    done
    for k in "${!PM_ACC[@]}"; do [[ "$k" == sub:* ]] && lines+=( "U"$'\x1f'"$k"$'\x1f'"${PM_ACC[$k]}"$'\x1f'"${PM_USE[$k]:-}"$'\x1f'"${PM_LATER[$k]:-}" ); done
    # noted, its pool not imported: nobody knows - the note stays (first, what was found now is written over it)
    for g in "${!PM_DS[@]}"; do
        IFS=$'\x1f' read -r ds s _ <<<"${PM_DS[$g]}"
        [[ -z "${have[${ds%%/*}]:-}" && "$(share_mode "$s")" != "off" ]] || continue
        lines=( "D"$'\x1f'"$g"$'\x1f'"${PM_DS[$g]}" "${lines[@]}" ); [[ -n "${PM_HELD[$g]:-}" ]] && lines+=( "W"$'\x1f'"$g" )
        [[ -n "${PM_EMPTY[$g]:-}" && -z "${PART_EMPTY[$g]:-}" ]] && lines+=( "E"$'\x1f'"$g" )
    done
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
            if [[ -n "${slept[$b]:-}" || -z "${here[$b]:-}" ]]; then x="${old[$b]:-}"
            elif parts_filled "${INV_BASE_PATH[$b]}/$r"; then x=1
            else x=""; [[ -n "${old[$b]:-}" ]] && { parts_touch "${INV_BASE_PATH[$b]}/$r" || ! parts_read "$b" "$r"; } && x=1; fi
            # no note of the folder yet (the first night): it may have lain in the dataset that isn't mounted there - also when another
            # pool or disk has a folder of that name with something in it, else that one alone would be known from now on
            [[ -z "$x" && -z "${PM_PATH[$r]:-}" ]] && parts_touch "${INV_BASE_PATH[$b]}/$r" && x=1
            [[ -n "$x" ]] && lines+=( "P"$'\x1f'"$r"$'\x1f'"$b" )
        done
        for k in "${!held[@]}"; do           # on a pool or disk that is away; a folder not noted before may have lain there
            b="${k#*$'\x1f'}"
            [[ "${k%%$'\x1f'*}" == "$s" && -z "${INV_BASE_PATH[$b]:-}" && ( -n "${old[$b]:-}" || -z "${PM_PATH[$r]:-}" ) ]] && lines+=( "P"$'\x1f'"$r"$'\x1f'"$b" )
        done
    done
    unset -f note_old note_ds
    if printf '%s\n' "${lines[@]}" | jq -Rnc --arg run "${TS:-}" --argjson time "$(date +%s)" '
            def n: tonumber? // 0;
            def names: split("\u001e") | map(select(length > 0));
            reduce (inputs | select(length > 0) | split("\u001f")) as $l
              ({v: 1, run: $run, time: $time, shares: {}, paths: {}, ds: {}, accepted: {}};
               if   $l[0] == "S" then .shares[$l[1]] = {on: {}}
               elif $l[0] == "B" then .shares[$l[1]].on[$l[2]] = {n: ($l[3] | n), g: $l[4], id: $l[5], s: []}
               elif $l[0] == "F" then .shares[$l[1]].on[$l[2]].s += [$l[3]]
               elif $l[0] == "P" then .paths[$l[1]] += [$l[2]]
               elif $l[0] == "D" then .ds[$l[1]] = {name: $l[2], share: $l[3], rel: $l[4], on: $l[5]}
               elif $l[0] == "A" then .accepted[$l[1]] = ($l[2] | n)
               elif $l[0] == "U" then .accepted[$l[1]] = {time: ($l[2] | n), users: ($l[3] | names), later: ($l[4] | names)}
               elif $l[0] == "W" then (if .ds[$l[1]] then .ds[$l[1]].held = true else . end)
               elif $l[0] == "E" then (if .ds[$l[1]] then .ds[$l[1]].empty = true else . end)
               else . end)' >"$tmp" 2>/dev/null && [[ -s "$tmp" ]]; then
        chmod 600 "$tmp"; mv -f "$tmp" "$PARTS_FILE"
    else
        log "  The notes of what lies where (parts.json) could not be written - the last ones stay"
    fi
    rm -f "$tmp"
    PARTS_SLEPT=(); for b in "${!slept[@]}"; do PARTS_SLEPT[$b]=1; done
    return 0
}

# parts_net (Kopia's list of snapshots on stdin) - the net below all this, for what nobody thought of (2.87.3; up to 2.87.2 only none
#   at all): a source whose state of this run has less than half the files or the bytes of the state before is said, with both
#   numbers - not for a small one (before: under 20 files and under 100 MiB), and once: said again only after the source was back
#   at the files or bytes it had before the drop last said (a new high), so an inbox emptied every night is said seldom. None at all
#   while every state before had some keeps its own words, once. Only a warning: nothing is held, deleted or kept for it - a share
#   its user emptied looks the same. 2.87.4 (the move page): when the state before isn't one of this server's (parts_prev_other:
#   the old server's, its sources going on under the same names after a move, or from before this server's records), the drop
#   has words of its own (source_shrank_other, source_empty_other) - what isn't back here yet isn't in this backup
parts_net() {
    local l t n fw fn sw sn pr out="" other=""
    [[ -n "${TS:-}" ]] || return 0
    l="$(jq -r --arg u "$KOPIA_USER" --arg h "$KOPIA_HOST" --arg run "$TS" '
        def size: .size? | if type == "number" then . else 0 end;
        def big: .files >= 20 or (.size >= 104857600);
        # walk the states in order: a drop below half is said when no drop was said yet, or the source has been back at the
        # files or bytes it had before the last one said (hf, hb) since - the maxima since then (mf, mb) include the state before
        def said: reduce (.[1:] | to_entries[]) as $e ({prev: .[0], hf: null, hb: null, mf: 0, mb: 0, last: false};
            .prev as $p | $e.value as $s
            | (($p | big) and ($s.files * 2 < $p.files or $s.size * 2 < $p.size)) as $drop
            | ([.mf, $p.files] | max) as $mf | ([.mb, $p.size] | max) as $mb
            | if $drop and (.hf == null or (.hf > 0 and $mf >= .hf) or (.hb > 0 and $mb >= .hb))
              then {prev: $s, hf: $p.files, hb: $p.size, mf: 0, mb: 0, last: true}
              else {prev: $s, hf, hb, mf: $mf, mb: $mb, last: false} end) | .last;
        [.[]? | select(.source.userName == $u and .source.host == $h and (.incompleteReason // "") == "" and (.rootEntry.summ.files | type) == "number")]
        | group_by(.source.path)[] | sort_by(.startTime // "") | select(length > 1 and (.[-1].description // "" | tostring | endswith($run)))
        | (.[-1].source.path | split("/")[-1]) as $n | select($n | test("[\u0000-\u001f]") | not)
        | [.[].rootEntry.summ | {files, size: size}] as $st | $st[-1] as $is | $st[-2] as $was
        | (.[-2].description // "" | tostring | split(" ") | .[-1]) as $prev
        | if $is.files == 0 then select(all(.[:-1][]; .rootEntry.summ.files > 0)) | ["E", $n, 0, 0, 0, 0, $prev]
          elif ($st | said) then ["S", $n, $was.files, $is.files, $was.size, $is.size, $prev]
          else empty end | map(tostring) | join("\u001f")' 2>/dev/null)" || l=""
    while IFS=$'\x1f' read -r t n fw fn sw sn pr; do
        case "$t" in
            E) [[ -n "${PARTS_NET_SAID[$n]:-}" ]] && continue; PARTS_NET_SAID[$n]=1       # 2.94: the same source is empty on every Kopia target - said once a run
               if parts_prev_other "$pr"; then other+="${other:+, }$n"; else out+="${out:+, }$n"; fi ;;
            S) [[ -z "${PARTS_NET_SAID[S:$n]:-}" ]] || continue; PARTS_NET_SAID[S:$n]=1
               if parts_prev_other "$pr"; then
                   warn_code source_shrank_other "Far fewer files or bytes in this backup than in the one before: $n - files $fw -> $fn, size $(human "$sw") -> $(human "$sn"). The one before is not one of this server's backups (another server's - a move - or from before this server's records): what is not back on this server yet is not in this one, the earlier backups still have it" \
                       source="$n" files_was="$fw" files="$fn" size_was="$(human "$sw")" size="$(human "$sn")"
               else
                   warn_code source_shrank "Far fewer files or bytes in this backup than in the one before: $n - files $fw -> $fn, size $(human "$sw") -> $(human "$sn"). Meant so: nothing to do; else look where they are, the earlier backups still have them" \
                       source="$n" files_was="$fw" files="$fn" size_was="$(human "$sw")" size="$(human "$sn")"
               fi ;;
        esac
    done <<<"$l"
    [[ -n "$out" ]] && warn_code source_now_empty "Without a single file in this backup, the one before had some: $out - meant so: nothing to do; else look where the files are, the earlier backups still have them" sources="$out"
    [[ -n "$other" ]] && warn_code source_empty_other "Without a single file in this backup: $other - the one before is not one of this server's backups (another server's - a move - or from before this server's records): what is not back on this server yet is not in this one, the earlier backups still have it" sources="$other"
    return 0
}

# parts_prev_other <run>  - (2.87.4, the move page) yes when the state before of a source was made by no run of this server's:
#   the old server's (a new server whose Kopia goes on with the old sources under the same names) or one from before this
#   server's records. <run> is the id in that state's description («uso-backup <run>»). By history.jsonl's real runs (a skipped
#   one is none): a run with that id counts by its identity (packages.server: this server's - place_server_ids -, or none
#   noted, an engine before 2.87.3: this server's). Another identity alone is no other server (a new stick changes it too):
#   only when none of the last run's pools and disks is here either (PARTS_STORE no). An id the history doesn't have is
#   another's - unless a run of this server's is older (then one of its own died before its line) or the history is full
#   (skipped lines count, they push runs out too) and its runs begin after it (not known). Not known is never another's: a
#   description in another shape, a history that can't be read - the warning stays as before
parts_prev_other() {
    local r="$1" ids v f="$UB_STATE/history.jsonl"
    [[ "$r" =~ ^[0-9]{8}-[0-9]{4}$ ]] || return 1
    ids="${PLACE_IDS:-}"
    [[ -n "$ids" ]] || { declare -F place_server_ids >/dev/null && ids="$(place_server_ids)"; }
    [[ -n "$ids" ]] || return 1
    [[ -e "$f" ]] || return 0                # no record of a run here at all: the state before is another's
    v="$(jq -nRr --arg r "$r" --arg i "$ids" --argjson max "${UB_HISTORY_MAX:-200}" --arg store "${PARTS_STORE:-}" '($i | split(",")) as $mine
        | [inputs] as $lines | [$lines[] | fromjson? | select(type == "object" and (.run | type) == "string" and .result != "skipped")
           | {run, own: ((.packages | if type == "object" then .server else null end) as $s
                         | if ($s | type) == "array" then $store != "no" or ([$s[] | strings] as $x | ($x - ($x - $mine)) | length) > 0 else true end)}] as $h
        | ($h | map(select(.run == $r))) as $hit
        | if ($hit | length) > 0 then (if $hit[0].own then "here" else "other" end)
          elif any($h[]; .own and .run < $r) then "here"
          elif ($lines | length) >= $max and all($h[]; .run > $r) then "here"
          else "other" end' "$f" 2>/dev/null)" || return 1
    [[ "$v" == "other" ]]
}

# parts_accept <key> (backup.sh --part-accept, behind the lock): «that's intended» - only for a part that is missing now.
#   A pool or disk: forgotten (it is noted again once files are found there); a dataset: accepted until a run finds it mounted
parts_accept() {
    local key="$1" tmp="$UB_STATE/.parts.json.$$" cur=/dev/null s
    local -a k=()
    # it is back, or nothing that is backed up needs it any more: the page's file says so from now on
    in_list "$key" "${PART_LIST[@]}" || { parts_held_write; jq -nc '{ok: false, why: "not_missing"}'; return 0; }
    if [[ "${PART_KIND[$key]}" == "ds" ]] && parts_place && [[ "$PT_KEY" == "$key" ]]; then jq -nc '{ok: false, why: "place"}'; return 0; fi
    if [[ "${PART_WHY[$key]}" == "unreadable" ]]; then jq -nc '{ok: false, why: "unreadable"}'; return 0; fi     # nobody means a read error
    # (1.99.6) a pool with another dataset at its place: forgetting the pool would take the one on top for it - it is unmounted instead
    if [[ "${PART_KIND[$key]}" == "base" && "${PART_WHY[$key]}" == "covered" ]]; then jq -nc '{ok: false, why: "covered"}'; return 0; fi
    [[ "$PM_STATE" == "ours" ]] && cur="$PARTS_FILE"
    if while IFS=$'\x1f' read -r s _; do if [[ -n "$s" ]]; then printf '%s\n' "$s"; fi; done <<<"${PART_IN[$key]}" \
        | jq -Rnc --slurpfile cur "$cur" --arg key "$key" --argjson now "$(date +%s)" '[inputs | select(length > 0)] as $sh
            | ($key | sub("^[a-z]+:"; "")) as $n | ($cur[0] // {v: 1, run: "", time: $now, shares: {}, paths: {}, ds: {}, accepted: {}})
            | if ($key | startswith("ds:")) then .accepted[$key] = $now
              else .shares |= with_entries(.value.on |= ((. // {}) | del(.[$n])))
                 | .paths |= ((. // {}) | map_values(map(select(. != $n))) | with_entries(select(.value | length > 0)))
                 | reduce $sh[] as $s (.; .shares[$s] //= {on: {}}) end' >"$tmp" 2>/dev/null && [[ -s "$tmp" ]] && chmod 600 "$tmp" && mv -f "$tmp" "$PARTS_FILE" 2>/dev/null; then
        k=(); for s in "${PART_LIST[@]}"; do [[ "$s" == "$key" ]] || k+=( "$s" ); done
        PART_LIST=( "${k[@]}" )
        parts_held_write
        [[ "$key" == base:* ]] && unheld_scan        # nobody waits for the folders on it any more
        jq -nc --arg k "$key" --arg n "${PART_NAME[$key]}" '{ok: true, key: $k, name: $n}'
    else
        rm -f "$tmp"; jq -nc '{ok: false, why: "write"}'
    fi
    return 0
}

# parts_base_accept <base:key> (2.93) - one click, two that may wait for a disk or pool: this file (what its notes or settings.ini know
#   there) and the unencrypted USB disks (lib/files.sh files_meant_say: assigned, not mounted, and the share may use it - no file there
#   has to be known). One line of JSON; the yes counts when one of them waited for it. A disk that can't be read is refused for both.
#   «write» means that nothing was taken, by neither: the USB disks' first, and back again when this file can't be written
parts_base_accept() {
    local a b="" k
    local -A was=()
    local -a new=()
    if declare -F files_meant_say >/dev/null && [[ "${PART_WHY[$1]:-}" != "unreadable" ]]; then
        files_meant_read; for k in "${!FL_MEANT[@]}"; do was[$k]=1; done
        b="$(files_meant_say accept "$1")"
        if jq -e '.why? == "write"' <<<"$b" >/dev/null; then printf '%s\n' "$b"; return 0; fi
    fi
    a="$(parts_accept "$1")"
    if [[ -n "$b" ]] && jq -e '.why? == "write"' <<<"$a" >/dev/null; then
        files_meant_read; for k in "${!FL_MEANT[@]}"; do [[ -n "${was[$k]:-}" ]] || new+=( "$k" ); done
        (( ${#new[@]} == 0 )) || files_meant_note del "${new[@]}"
    elif [[ -n "$b" ]] && jq -e '.ok == true' <<<"$b" >/dev/null; then a="$b"; fi
    printf '%s\n' "$a"
    return 0
}

# parts_meant <accept|undo> <sub:… key[,key…]> (backup.sh --part-accept, --part-undo, behind the lock, after parts_look) - the same
#   word for folders no snapshot can hold (common.sh unheld_scan), or taken back; only for those that are there now. The yes holds
#   for who uses the folder at the click - not for one who came since the look the page shows: that one is shown first. What is
#   backed up stays the same either way: they are in no backup, the run only stops, or starts again, to warn about them
parts_meant() {
    local x b id u n tmp="$UB_STATE/.parts.json.$$" cur=/dev/null
    local -a want=() keys=()
    local -A seen=()
    IFS=',' read -r -a want <<<"$2"
    while IFS=$'\x1f' read -r x u; do [[ -n "$x" ]] && seen[$x]=$'\x1e'"$u"$'\x1e'; done \
        < <(jq -r 'select(.v == 1) | .items[]? | select((.key? // "") != "") | [.key, (.users? // [] | join("\u001e"))] | join("\u001f")' "$UB_STATE/unheld.json" 2>/dev/null)
    unheld_scan
    for x in "${UNHELD[@]}"; do
        IFS=$'\x1f' read -r _ b _ _ _ id u <<<"$x"
        unheld_key "$b" "$id" && in_list "$UK" "${want[@]}" || continue
        if [[ "$1" == "accept" ]]; then
            while IFS= read -r -d $'\x1e' n; do [[ -z "$n" || "${seen[$UK]:-}" == *$'\x1e'"$n"$'\x1e'* ]] || continue 2; done <<<"$u"$'\x1e'
        fi
        keys+=( "$UK"$'\x1f'"$u" )
    done
    (( ${#keys[@]} )) || { jq -nc '{ok: false, why: "not_missing"}'; return 0; }
    [[ "$PM_STATE" == "ours" ]] && cur="$PARTS_FILE"
    if printf '%s\n' "${keys[@]}" | jq -Rnc --slurpfile cur "$cur" --arg how "$1" --argjson now "$(date +%s)" '[inputs | select(length > 0) | split("\u001f")] as $k
            | ($cur[0] // {v: 1, run: "", time: $now, shares: {}, paths: {}, ds: {}, accepted: {}})
            | .accepted = reduce $k[] as $x ((if (.accepted | type) == "object" then .accepted else {} end);
                if $how == "undo" then del(.[$x[0]]) else .[$x[0]] = {time: $now, users: ($x[1] | split("\u001e") | map(select(length > 0))), later: []} end)' >"$tmp" 2>/dev/null && [[ -s "$tmp" ]]; then
        chmod 600 "$tmp"; mv -f "$tmp" "$PARTS_FILE"
        parts_load; unheld_write
        printf '%s\n' "${keys[@]}" | jq -Rnc '{ok: true, keys: [inputs | select(length > 0) | split("\u001f")[0]]}'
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
    inv_scan; [[ -n "$ZFS_BAD" ]] && { jq -nc '{ok: false, why: "zfs"}'; return 0; }
    docker_load; vm_load; parts_look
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
# parts_zfs_whole - the setup: no look, no proposal, nothing written from a list of datasets that isn't whole (inv_scan)
parts_zfs_whole() {
    [[ -z "$ZFS_BAD" ]] && return 0
    [[ "$ZFS_BAD" == "-" ]] && { bad_as zfs_silent_some "ZFS did not name all datasets of a pool, and did not say which pool - nothing was changed. Look at the pools (Main, or zpool status), then look again"; exit 1; }
    bad_as zfs_silent "ZFS did not name all datasets of the pool $ZFS_BAD - nothing was changed. Look at the pool (Main, or zpool status), then look again" pool "$ZFS_BAD"
    exit 1
}
# parts_targets -> the shares that go to Kopia and miss a part, one per line: their sources are nobody's leftovers, also when
#   nothing of them is here and so they aren't in the plan
parts_targets() {
    local k s
    for k in "${!PART_IN[@]}"; do while IFS=$'\x1f' read -r s _; do [[ -n "$s" ]] && printf '%s\n' "$s"; done <<<"${PART_IN[$k]}"; done | LC_ALL=C sort -u
}
# parts_render <share> -> 0 when Apply must write its id and locations as they were (a part of it is missing)
parts_render() { [[ -n "$(old "share|$1|id")$(old "share|$1|locations")" ]] && parts_share_away "$1"; }
