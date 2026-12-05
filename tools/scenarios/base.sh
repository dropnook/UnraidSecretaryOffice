#!/bin/bash
# A test VM back to its base (playbook §3) - on the VM as root, idempotent, about a minute. NEVER deletes: what is not
# base is set aside (the data folder as <data>.aside-<stamp>, leftovers in a share as <root>/.uso-base-aside/<stamp>/~…~,
# ZFS snapshots renamed @uso-aside-<stamp>-…, flash files under scenarios-aside/<stamp>/); only --prune removes asides,
# all but the newest 3. Every uso-wip-* share, container, folder and dataset is left alone, and so is what a partner
# sent (…/UnraidSecretaryOffice-partners/…).
#
#   bash base.sh [--dry]            what it would do, changing nothing (read it before the first real reset)
#   bash base.sh                    the reset: steps 1-7 below
#   bash base.sh --full             the demo apps made anew (`apps.sh --recreate all`)
#   bash base.sh --make [--dry]     the base made anew from a scripted first setup through the mailbox: the office's data
#                                   folder aside, a fresh one, desks hired, Mr. Backupsy set up (the default for
#                                   everything: BACKUP_PRESET), schedules, Ms. Moverelli's X and rules, the drill - then
#                                   kept as <data>.base/ (data.tar, cron, manifest) and the reset done with it
#   bash base.sh --prune [--dry]    asides older than the newest 3 removed (data folders, share asides, snapshots, flash)
#   bash base.sh --profile mixed    the reset to another base profile (base/<host>/profile-<name>.env, kept as
#                                   <data>.base-<name>/; USO_BASE_PROFILE=<name> the same): its objects made (Tower's mixed
#                                   one: tools/scenarios/base-mixed.sh), the default reset takes them away again. The profile
#                                   the server is on: $OFFICE_FLASH/scenarios-profile (none = default)
#   bash base.sh --profile <name> --save   the data folder as it is now kept as that profile's base (tools/scenarios/
#                                   mixed-make.sh makes the mixed one: default reset, objects, pairing, Apply, then --save)
#
# Steps: 0 refuse while anything of the office's runs (a backup run or setup, restore, drill, Jack Streamer's or Ms.
# Moverelli's run - the plugin's own pattern - or the engine's or her lock held); the Tower lock (flock
# /tmp/uso-scenarios.lock, resilienz/wave1/_shared.md) for the whole reset. 1 office: the agent stopped, the engine's
# mounts under /mnt/addons/UnraidSecretaryOffice unmounted, the data folder aside, <data>.base/data.tar unpacked, CARRY
# folders copied over from the old one (a time in them ahead of now dropped), the plugin's cron file from
# <data>.base/cron. 2 shares: the base's from base/<host>/shares.list (cfg compared with base/<host>/shares/), the test
# shares (base/test-shares.list) via the states' share_make/put_files, others reported (share_remove where there).
# 3 engine leftovers aside: @uso-backup-* and @uso-plan-* snapshots, .btrfs-snap (a share's, and a pool's or disk's
# own), the backup place's apps/ vms/ server/ flash/, .uso-backup* in app and VM folders, the storeroom, *.aside-<n>,
# *.restored-<n>, *.partial, .uso-drill-*. 4 apps (Tower): apps.sh all - when there.
# 5 VMs, only on a base with VMs (base.env VMS=yes): vm_make - when there; on one without, VMs of the base found there
# are said and left. 6 Unraid: the mover's schedule, Mover Tuning, User Scripts, parity check, disks spun up,
# NTP, the time zone, Docker's host access off (said), unread notifications archived (Unraid's notify archive). 7 the
# agent started, its heartbeat, then `check standard` against the base (lib.sh, once it is there) and the plan's change
# list against base/<host>/plan-changes.known.
# Facts per VM: base/<tower|test3>/base.env. Exit 0 the base is there, 1 a step failed (said), 2 refused / wrong call.
set -u
SC=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
TREE=$(cd "$SC/../.." && pwd)

dry=0 full=0 make=0 prune=0 made=0 save=0 profile=${USO_BASE_PROFILE:-default}
ARGS=("$@")
while (($#)); do
    case $1 in
        --dry) dry=1 ;;
        --full) full=1 ;;
        --make) make=1 ;;
        --prune) prune=1 ;;
        --save) save=1 ;;
        --profile) profile=${2:-}; shift ;;
        -h|--help) sed -n '2,39p' "$0"; exit 0 ;;
        *) echo "base: unknown argument $1" >&2; exit 2 ;;
    esac
    shift
done

T0=$SECONDS
STAMP=$(date +%Y%m%d-%H%M%S)
fails=0
log() { echo "base: $*"; }
warn() { echo "base: ! $*"; }
# act <what> <cmd…>: said, and done unless --dry; a failure counted
act() {
    local what=$1
    shift
    if ((dry)); then echo "base: would $what"; return 0; fi
    echo "base: $what"
    # in a subshell: a helper of the others' that trips over `set -u` or exits ends only itself, never the reset
    ( "$@" ) || { warn "failed: $what"; fails=$((fails + 1)); return 1; }
}

# ---------------------------------------------------------------------------------------- the helpers of the others
# lib.sh (H1) and the states (H2: share_make, put_files, share_remove, …; H4: vm_make, unraid_schedule_set, …), sourced
# before our own names are set; a function counts only when it does more than `:` (the skeleton's stubs)
if [[ -f $SC/lib.sh ]]; then
    # shellcheck disable=SC1091
    . "$SC/lib.sh" >/dev/null 2>&1
fi
real_fn() { declare -F "$1" >/dev/null && declare -f "$1" | sed '1,2d;$d' | grep -qvE '^\s*:;?\s*(#.*)?$'; }

# --------------------------------------------------------------------------------------------------------- the facts
P=/usr/local/emhttp/plugins/unraid-secretary-office
RUN=/var/run/unraid-secretary-office
CFG=/boot/config/plugins/unraid-secretary-office/unraid-secretary-office.cfg
CRON=/boot/config/plugins/unraid-secretary-office/unraid-secretary-office.cron
FLASH_ASIDE=/boot/config/plugins/unraid-secretary-office/scenarios-aside
LOCK=/tmp/uso-scenarios.lock
JOBS="^((/usr)?(/bin/)?bash $P/backup/(backup|setup)\.sh|([^ ]*/)?php $P/agent/agent\.php job (restore|restore-drill|embycache|gather|moverelli)( |\$))"

[[ $(id -u) == 0 ]] || { echo "base: runs as root on the test VM" >&2; exit 2; }
addrs=$(ip -4 -o addr show | awk '{print $4}' | cut -d/ -f1)
if grep -qxF 192.168.7.111 <<<"$addrs"; then HOST=tower
elif grep -qxF 192.168.7.197 <<<"$addrs"; then HOST=test3
elif grep -qxF 192.168.7.193 <<<"$addrs"; then HOST=test4
else echo "base: not a test VM (Tower 192.168.7.111, USOTest3VM 192.168.7.197, USOTest4 192.168.7.193) - refused" >&2; exit 2; fi
BASE=$SC/base/$HOST
[[ -f $BASE/base.env ]] || { echo "base: no $BASE/base.env" >&2; exit 2; }
HIRE='' BACKUP_PRESET=auto BACKUP_CRON='' MOVERELLI_X='' MOVERELLI_CRON='' MOVERELLI_RULES='' DRILL='' MOVER_SCHEDULE='' LOCALTIME='' CARRY='' DOCKER=no VMS=no
# shellcheck disable=SC1090
. "$BASE/base.env"
D=$(sed -n 's/^DATA_DIR="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "$CFG" 2>/dev/null | head -1)
[[ $D == /mnt/*/* && $D != *..* ]] || { echo "base: no data folder in $CFG" >&2; exit 2; }
DB=$D.base
# the base profile: default, or base/<host>/profile-<name>.env over base.env (its own kept base <data>.base-<name>/); the
# profile the server is on now noted on the flash (a reboot keeps it — the profile's VMs stay too)
PROFILE_NOTE=/boot/config/plugins/unraid-secretary-office/scenarios-profile
[[ $profile =~ ^[a-z][a-z0-9-]*$ ]] || { echo "base: «$profile» is no profile name" >&2; exit 2; }
was_profile=$(cat "$PROFILE_NOTE" 2>/dev/null); was_profile=${was_profile:-default}
if [[ $profile != default ]]; then
    [[ -f $BASE/profile-$profile.env ]] || { echo "base: no profile $profile here ($BASE/profile-$profile.env)" >&2; exit 2; }
    # shellcheck disable=SC1090
    . "$BASE/profile-$profile.env"
    DB=$D.base-$profile
    ((make)) && { echo "base: a profile's base is made from the Mac (tools/scenarios/mixed-make.sh), then kept with --save" >&2; exit 2; }
fi
[[ -f $SC/base-$profile.sh ]] && . "$SC/base-$profile.sh"
# the default reset takes a profile's objects away (base-mixed.sh notes them on the flash)
[[ -f $SC/base-mixed.sh ]] && ! declare -F mixed_objects_remove >/dev/null && . "$SC/base-mixed.sh"
[[ $VMS == yes || $VMS == no ]] || { echo "base: VMS=$VMS in $BASE/base.env - yes or no" >&2; exit 2; }
# a kernel panicked in ZFS (a process stuck in D at spl_panic: Tower's OpenZFS on Unraid 7.4.0-rc.2, a drill re-mounting a
# .zfs/snapshot whose expiry unmount had hung — 2026-10-30 and 2026-10-31): it holds its locks for ever, nothing of the
# base can run until a reboot — said at once instead of a refused step 0 and a timed-out run
_panicked=$(ps -eo pid,stat,wchan:20,comm --no-headers 2>/dev/null | awk '$2 ~ /^D/ && $3 == "spl_panic" {printf "%s%s (%s)", (c++ ? ", " : ""), $1, $4}')
[[ -z $_panicked ]] || { echo "base: the kernel has panicked in ZFS - pid $_panicked stuck at spl_panic: reboot $(hostname) first" >&2; exit 2; }
# its forerunner, said only: the snapshot expiry unmount threads stuck in D (they did all night without harm — the panic
# needs a re-mount of a stuck snapshot)
_stuck=$(ps -eo stat,wchan:20,comm --no-headers 2>/dev/null | awk '$1 ~ /^D/ && $3 ~ /zfsctl_snapshot_unmo/' | wc -l)
((_stuck == 0)) || echo "base: note - $_stuck zfsctl_snapshot_unmount thread(s) stuck in D, $(mount 2>/dev/null | grep -c '/\.zfs/snapshot/') .zfs/snapshot automounts: a drill that re-mounts a stuck snapshot may panic the kernel (OpenZFS on 7.4.0-rc.2) - a reboot clears it" >&2
# the Tower lock for the whole reset, taken first (another worker's experiment holds it while its job runs; not for a
# dry run: it changes nothing): base.sh runs again under `flock -o` - the lock's fd never reaches a child (the agent it
# starts would hold the lock for its whole life). A caller holding the lock says USO_SC_LOCKED=1.
if ((!dry)) && [[ ${USO_SC_LOCKED:-} != 1 ]]; then
    USO_SC_LOCKED=1 flock -o -w 1800 -E 75 "$LOCK" bash "$0" "${ARGS[@]}"
    code=$?
    ((code == 75)) && echo "base: the Tower lock ($LOCK) stayed busy for 30 min - refused" >&2 && exit 2
    exit $code
fi
log "$HOST ($(hostname)), data folder $D, base $DB (profile $profile, the server was on $was_profile)$( ((dry)) && echo ' - dry run, nothing changes')"

# the pools and disks mounted under /mnt (their share roots are where leftovers lie)
roots() { findmnt -rn -o TARGET | grep -E '^/mnt/[^/]+$' | grep -vE '^/mnt/(user|user0|addons|rootshare|remotes|disks)$' | sort -u; }
array_started() { grep -q '^mdState="STARTED"' /var/local/emhttp/var.ini; }

# ------------------------------------------------------------------------------------------------- 0. may it run?

refuse=''
array_started || refuse="${refuse}the array is not started; "
# a fresh agent (an install, a dev-sync) starts its own setup look via at right away: a short job, waited for (release
# 1.74.4, 2026-10-28: the base refused 5 s after the update, the look still running) — a long one still refuses
for _ in $(seq 120); do pgrep -f "$JOBS" >/dev/null 2>&1 || break; sleep 1; done
pgrep -f "$JOBS" >/dev/null 2>&1 && refuse="${refuse}a job of the office runs ($(pgrep -af "$JOBS" | head -1 | cut -c1-120)); "
# the engine's lock and hers: held = flock -n fails (on the pool path too - shfs answers for the backing file)
held() {
    local f p
    for f in "$@"; do
        [[ -e $f ]] || continue
        flock -n -E 99 "$f" true 2>/dev/null; [[ $? == 99 ]] && return 0
        p=$(readlink -f "$f" 2>/dev/null)
        [[ -n $p && $p != "$f" && -e $p ]] && { flock -n -E 99 "$p" true 2>/dev/null; [[ $? == 99 ]] && return 0; }
    done
    return 1
}
held "$D/unraid-backup/state/lock" && refuse="${refuse}the engine's lock is held (a backup run or setup); "
held "$D/moverelli/office-run.lock" "$D/moverelli/night.lock" && refuse="${refuse}Ms. Moverelli's run lock is held; "
if ((!make && !prune && !save)) && [[ ! -f $DB/data.tar ]]; then
    refuse="${refuse}no base yet ($DB/data.tar) - make it once: $([[ $profile == default ]] && echo 'base.sh --make' || echo "tools/scenarios/mixed-make.sh on the Mac"); "
fi
if [[ -n $refuse ]]; then
    if ((dry)); then warn "would refuse: ${refuse%; }"; else echo "base: refused - ${refuse%; }" >&2; exit 2; fi
fi

# -------------------------------------------------------------------------------------------------------- --prune
# all but the newest 3 of each kind of aside base.sh made
if ((prune)); then
    old() { sort -r | awk 'NR > 3'; }
    for x in $(ls -d "$D".aside-* 2>/dev/null | old); do act "remove the old data folder aside $x" rm -rf -- "$x"; done
    for x in $(ls -d "$DB".aside-* 2>/dev/null | old); do act "remove the old base aside $x" rm -rf -- "$x"; done
    for r in $(roots); do
        # a pool's or disk's own (the engine's btrfs snapshots: read-only subvolumes - rm can't take them)
        for x in $(ls -d "$r"/.uso-base-aside/[0-9]* 2>/dev/null | old); do
            act "remove the old aside $x" bash -c 'for v in "$1"/btrfs-snap/*; do [[ -d $v ]] && btrfs subvolume delete "$v" >/dev/null; done; rm -rf -- "$1"' _ "$x"
        done
        for s in "$r"/*/.uso-base-aside; do
            [[ -d $s ]] || continue
            for x in $(ls -d "$s"/[0-9]* 2>/dev/null | old); do act "remove the old share aside $x" rm -rf -- "$x"; done
        done
    done
    for x in $(ls -d "$FLASH_ASIDE"/[0-9]* 2>/dev/null | old); do act "remove the old flash aside $x" rm -rf -- "$x"; done
    if command -v zfs >/dev/null; then
        keep=$(zfs list -H -t snapshot -o name 2>/dev/null | sed -n 's/.*@uso-aside-\([0-9]\{8\}-[0-9]\{6\}\)-.*/\1/p' | sort -ru | head -3 | paste -sd'|')
        zfs list -H -t snapshot -o name 2>/dev/null | grep '@uso-aside-' | grep -v '/UnraidSecretaryOffice-partners' \
            | { [[ -n $keep ]] && grep -vE "@uso-aside-($keep)-" || cat; } | while read -r s; do
            act "destroy the old snapshot aside $s" zfs destroy "$s"
        done
    fi
    log "pruned in $((SECONDS - T0)) s"
    exit $((fails ? 1 : 0))
fi

agent_up() {        # the heartbeat in RAM fresh (< 30 s) from a live agent
    local f=$RUN/agent.json
    [[ -f $f ]] && (($(date +%s) - $(stat -c %Y "$f") < 30)) && grep -q '"running":true' "$f"
}
agent_wait() {
    local i
    for ((i = 0; i < ${1:-90}; i++)); do agent_up && return 0; sleep 1; done
    return 1
}
agent_stop() { bash "$P/scripts/agent.sh" stop >/dev/null; }
# the agent started with no descriptor above 2 (a caller's `flock <lock>` without -o would hand it the Tower lock for its
# whole life - seen on Tower 2026-10-18 22:30)
agent_start() { (cd / && exec bash -c 'for f in /proc/$$/fd/*; do f=${f##*/}; ((f > 2)) && eval "exec $f>&-"; done 2>/dev/null; exec bash "$1" start' _ "$P/scripts/agent.sh" </dev/null >/dev/null) && agent_wait 90; }

# ------------------------------------------------------------------------------- steps 2 and 4 (run here or before --make)
# aside_in <share root> <path inside it>: moved to <root>/.uso-base-aside/<stamp>/~<path with / as %>~ (the same
# disk: a rename — used by step 2's test shares and step 3; the ~…~ name matches none of INV-LEFTOVER's patterns)
aside_in() {
    local root=$1 rel=$2 to
    to=$root/.uso-base-aside/$STAMP/~${rel//\//%}~
    act "set aside ${root}/${rel}" bash -c 'mkdir -p "$(dirname "$2")" && mv -- "$1" "$2"' _ "$root/$rel" "$to"
}
listed() { sed -e 's/#.*//' -e '/^[[:space:]]*$/d' "$1" 2>/dev/null; }
# the form fields of Unraid's share page (the states' share_apply sets only these); other cfg keys are reported
SHARE_FORM='^share(UseCache|CachePool|CachePool2|Allocator|SplitLevel|Include|Exclude|Floor|Comment|COW)$'
# test_files_there <share> <primary> <n>: the share's base files (n/2 × f1d-NNNN.bin, the rest f40d-) all on its primary
# and none of them on any other disk or pool — the whole share looked at (awake parts only), not just the primary
test_files_there() {
    local s=$1 prim=$2 n=$3 b on
    [[ $(compgen -G "/mnt/$prim/$s/f1d-*.bin" | wc -l) == $((n / 2)) && $(compgen -G "/mnt/$prim/$s/f40d-*.bin" | wc -l) == $((n - n / 2)) ]] || return 1
    for b in $(bases); do
        [[ $b == "$prim" ]] && continue
        base_asleep "$b" && continue
        on=$(compgen -G "/mnt/$b/$s/f1d-*.bin"; compgen -G "/mnt/$b/$s/f40d-*.bin"; true)
        [[ -z $on ]] || { log "test share $s: $(grep -c . <<<"$on") of its files on $b too (another copy of the primary's, or moved there)"; return 1; }
    done
}
shares_step() {
    step "2 shares"
    local s f k v use pool n fix=() other=() prim
    base_shares=$(listed "$BASE/shares.list"; [[ $profile != default ]] && printf '%s\n' ${PROFILE_SHARES:-})
    test_shares=$(listed "$SC/base/test-shares.list" | cut -f1)
    while IFS= read -r s; do
        [[ -n $s ]] || continue
        if [[ -f $BASE/shares/$s.cfg ]]; then
            if [[ ! -f /boot/config/shares/$s.cfg ]]; then warn "share $s: no cfg on the flash (the base has one)"
            elif ! diff -q <(tr -d '\r' < "$BASE/shares/$s.cfg") <(tr -d '\r' < "/boot/config/shares/$s.cfg") >/dev/null; then
                fix=() other=()
                while IFS='=' read -r k v; do
                    [[ -n $k ]] || continue
                    tr -d '\r' < "/boot/config/shares/$s.cfg" | grep -qxF "$k=$v" && continue
                    if [[ $k =~ $SHARE_FORM ]]; then fix+=("$k=${v//\"/}"); else other+=("$k"); fi
                done < <(tr -d '\r' < "$BASE/shares/$s.cfg")
                if ((${#fix[@]})) && real_fn share_apply; then act "share $s back to the base: ${fix[*]}" share_apply "$s" "${fix[@]}"
                elif ((${#fix[@]})); then warn "share $s: ${fix[*]} differ from the base (left: no share_apply)"; fi
                ((${#other[@]})) && warn "share $s: ${other[*]} differ from the base (not on Unraid's share form - left)"
            fi
        fi
        [[ -d /mnt/user/$s ]] || warn "share $s: not there (/mnt/user/$s)"
    done <<<"$base_shares"
    log "base shares: $(echo $base_shares)"
    # shares that aren't base (not the base's, not a test share, not uso-wip-*): an empty one removed by Unraid's own
    # «Delete» (share_remove), one with files left and reported - never deleted
    for f in /boot/config/shares/*.cfg; do
        [[ -f $f ]] || continue
        s=$(basename "$f" .cfg)
        grep -qxF "$s" <<<"$base_shares" && continue
        grep -qxF "$s" <<<"$test_shares" && continue
        [[ $s == uso-wip-* ]] && continue
        if find /mnt/*/"$s" -mindepth 1 -maxdepth 1 2>/dev/null | grep -q .; then
            warn "share $s is not base and has files - left (set it aside yourself, or add it to $(basename "$BASE")/shares.list)"
        elif real_fn share_remove; then act "remove the empty share $s (not base; Unraid's Delete)" share_remove "$s"
        else warn "share $s is not base - left (no share_remove)"; fi
    done
    # the test shares and their files: n of 1 MB on the share's primary, half a day old, half 40 days (birth time too:
    # put_files writes them with the clock set back)
    if real_fn share_make && real_fn put_files && real_fn share_primary; then
        while IFS=$'\t' read -r s use pool n; do
            [[ -n $s ]] || continue
            if [[ -f /boot/config/shares/$s.cfg ]]; then log "test share $s there"
            else act "make the test share $s ($use${pool:+, $pool})" share_make "$s" "$use" $([[ $pool != - ]] && echo "$pool") || continue; fi
            # a base with real disks (base.env REAL_DISKS, test3): the test share kept off them - Unraid's own mover
            # (a «yes» share at night) or the high-water allocator (a «no» share) would put its files there
            if [[ -n ${REAL_DISKS:-} && $use != only ]]; then
                local want have
                want=$(echo $REAL_DISKS | tr ' ' ',')
                have=$(tr -d '\r' < "/boot/config/shares/$s.cfg" 2>/dev/null | sed -n 's/^shareExclude="\(.*\)"$/\1/p')
                if [[ $have == "$want" ]]; then log "test share $s: off the real disks ($want)"
                elif real_fn share_apply; then act "test share $s: off the real disks (shareExclude=$want)" share_apply "$s" "shareExclude=$want"
                else warn "test share $s: may use the real disks $want (no share_apply)"; fi
            fi
            prim=$(share_primary "$s")
            if test_files_there "$s" "$prim" "$n"; then
                log "test share $s: its files there"
            else
                # anywhere else in the share (another disk or pool - Unraid's mover or a Move now took them there) or
                # not all of them: every one of them set aside (never deleted), then made anew on the primary (moved
                # back, a file would be born again there - Ms. Moverelli's age rule reads the birth)
                local b x=()
                for b in $(bases); do
                    base_asleep "$b" && continue
                    mapfile -t x < <(compgen -G "/mnt/$b/$s/f1d-*.bin"; compgen -G "/mnt/$b/$s/f40d-*.bin")
                    ((${#x[@]})) || continue
                    # as aside_in() does, one action for the disk's lot: <root>/.uso-base-aside/<stamp>/~<name>~
                    act "set aside ${#x[@]} test file(s) of $s on $b" bash -c 'to=$1/.uso-base-aside/$2; shift 2
                        mkdir -p "$to" && for f; do mv -- "$f" "$to/~${f##*/}~" || exit 1; done' _ "/mnt/$b/$s" "$STAMP" "${x[@]}"
                done
                act "test share $s: $((n / 2)) files 1 day old on $prim" put_files BASE "$prim" "$s" $((n / 2)) --age 1d
                act "test share $s: $((n - n / 2)) files 40 days old on $prim" put_files BASE "$prim" "$s" $((n - n / 2)) --age 40d
            fi
        done < <(listed "$SC/base/test-shares.list")
    else
        log "skipped: test shares ($(echo $test_shares | tr '\n' ' ')) - not built yet (the states' share_make/put_files)"
    fi
}
apps_step() {
    step "4 apps, 5 VMs"
    if [[ $DOCKER == yes ]]; then
        if [[ -f $SC/apps.sh ]]; then act "the demo apps (apps.sh$( ((full)) && echo ' --recreate') all)" bash "$SC/apps.sh" $( ((full)) && echo --recreate) all
        else log "skipped: apps - not built yet (apps.sh, H2)"; fi
    fi
    # every container of the base runs: one stopped (the VM itself stopped and started — nothing of Tower's base comes
    # back by itself, it has no autostart list: 2026-10-23) is started, databases first; scratch ones (uso-wip-*,
    # uso-drill-*) left
    if [[ $DOCKER == yes ]] && timeout 10 docker info >/dev/null 2>&1; then
        local stopped
        stopped=$(docker ps -a --filter status=exited --filter status=created --format '{{.Names}}' | grep -vE '^uso-(wip|drill)-' \
            | awk '/mariadb|postgres|redis|valkey|db/ {print; next} {r = r $0 "\n"} END {printf "%s", r}')
        for c in $stopped; do act "start the base's container $c (stopped)" docker start "$c"; done
        [[ -n $stopped ]] || log "every container of the base runs"
    fi
    # Docker's autostart list: the base has none (the array-stop cells add one with CT-AUTOSTART, their undo puts it
    # back) - one left by a cell whose undo didn't run is set aside: with it every later array stop brings the apps
    # back by itself (Tower 2026-10-21: the list of the dirty B12 run of 2026-10-20 07:56)
    if [[ $DOCKER == yes && -f /var/lib/docker/unraid-autostart ]]; then
        act "set aside Docker's autostart list (the base has none): /var/lib/docker/unraid-autostart → $FLASH_ASIDE/$STAMP/" \
            bash -c 'mkdir -p "$1" && mv -- /var/lib/docker/unraid-autostart "$1/"' _ "$FLASH_ASIDE/$STAMP"
    fi
    # 4 (H4): Tower's MinIO for the KP-S3-* states and the kopia container without anonymous volumes (a re-made one is
    # the same) - both when missing; Kopia stays on its filesystem repository
    if [[ $DOCKER == yes ]] && real_fn minio_make; then
        if docker inspect kopia >/dev/null 2>&1 && docker inspect -f '{{range .Mounts}}{{.Type}} {{end}}' kopia | grep -qw volume; then
            act "kopia: the image's /backups and /source bound (kopia_bind)" kopia_bind
        fi
        if [[ $(docker inspect -f '{{.State.Running}}' uso-minio 2>/dev/null) == true ]]; then log "MinIO (uso-minio) runs"
        else act "MinIO (uso-minio, bucket uso with Object Lock)" minio_make; fi
    fi
    # 5 (H4): the two VMs of the base, shut off - when the VM service runs and they are missing; only on a base with VMs
    # (base.env VMS=yes: Tower). On one without (VMS=no, the default: test3, test4) the VM service decides nothing: VMs
    # of the base found there are said and left - base.sh never deletes (test3 2026-10-28: the VM service on for a day's
    # work, every reset made them and the domains share, and the same reset's verify counted 7 changes)
    local v
    if [[ $VMS != yes ]]; then
        local there=0
        if virsh version >/dev/null 2>&1; then
            for v in plain agent; do
                virsh domstate "uso-vm-$v" >/dev/null 2>&1 && { warn "VM uso-vm-$v there but the base has no VMs - left"; there=1; }
            done
        fi
        ((there)) || log "skipped: VMs - the base has none (base.env VMS=no)"
    elif real_fn vm_make && virsh version >/dev/null 2>&1; then
        for v in plain agent; do
            if virsh domstate "uso-vm-$v" >/dev/null 2>&1; then
                [[ $(virsh domstate "uso-vm-$v" | head -1) == "shut off" ]] && log "VM uso-vm-$v there, shut off" \
                    || act "VM uso-vm-$v shut off (it was $(virsh domstate "uso-vm-$v" | head -1))" vm_shutdown "uso-vm-$v"
            else
                act "VM uso-vm-$v (vm_make $v)" vm_make "$v"
            fi
        done
    else log "skipped: VMs - no VM service here"; fi
}

# --------------------------------------------------------------------------------------------------------- --save
# the data folder as it is now kept as the profile's base (mixed-make.sh: after the default reset, the profile's objects,
# the pairing and Apply) — the agent stopped for the tar, started again
if ((save)); then
    [[ $profile != default ]] || { echo "base: --save keeps a profile's base (--profile <name>); the default one is made by --make" >&2; exit 2; }
    if ((dry)); then log "would keep $D as the base of profile $profile ($DB)"; exit 0; fi
    agent_stop
    [[ -d $DB ]] && mv -- "$DB" "$DB.aside-$STAMP"
    { mkdir -p "$DB" && chmod 700 "$DB" && tar -C "$D" -cpf "$DB/data.tar.new" . && mv "$DB/data.tar.new" "$DB/data.tar"; } || { warn "the base of $profile could not be kept"; agent_start; exit 1; }
    cp -p "$CRON" "$DB/cron" 2>/dev/null || : > "$DB/cron"
    {
        echo "made=$(date '+%Y-%m-%d %H:%M:%S')"
        echo "host=$HOST"
        echo "profile=$profile"
        echo "office=$(sed -n "s/.*const OFFICE_VERSION = '\([^']*\)'.*/\1/p" "$P/src/bootstrap.php")"
        echo "engine=$(sed -n 's/^UB_VERSION="\([0-9.]*\)".*/\1/p' "$P/backup/lib/common.sh" | head -1)"
        echo "unraid=$(sed -n 's/^version="\(.*\)"$/\1/p' /etc/unraid-version)"
    } > "$DB/manifest"
    printf '%s\n' "$profile" > "$PROFILE_NOTE"
    agent_start || warn "no heartbeat after 90 s"
    log "the base of profile $profile kept in $DB ($(du -sh "$DB/data.tar" | cut -f1))"
    exit 0
fi

# ------------------------------------------------------------------------------------------------- 1a. the office down
step() { echo; log "--- $*"; }
step "1 the office"
act "stop the agent" agent_stop
# the engine's mounts (keep_mounts=no: none should be there), deepest first
mounts=$(findmnt -rn -o TARGET | grep -E '^/mnt/addons/UnraidSecretaryOffice/(snapshots|btrfs-snap)/' | sort -r)
for m in $mounts; do act "unmount the engine's leftover mount $m" umount "$m"; done
[[ -z $mounts ]] && log "no engine mounts left under /mnt/addons/UnraidSecretaryOffice"

# (a profile's data folder set aside under a name of its own: the default reset never carries from it)
asidename=$D.aside-$STAMP$([[ $was_profile != default ]] && echo "-$was_profile")
if [[ -d $D ]]; then
    act "set the data folder aside: $D → $asidename" mv -- "$D" "$asidename"
else
    log "no data folder at $D (nothing to set aside)"
fi

# ------------------------------------------------------------------------------- --make: the scripted first setup
# through the mailbox as the buttons do it (src/mailbox.php askAgent, src/staff.php for hiring - the page's own path)
ask() {             # ask <desk.action> [json] [wait s] → the answer (state left out); 1 on ok:false
    local body=${2-}
    [[ -n $body ]] || body='{}'
    php -r '
        $P = "/usr/local/emhttp/plugins/unraid-secretary-office";
        require "$P/src/bootstrap.php"; require_once "$P/src/mailbox.php";
        $d = json_decode($argv[2] ?? "{}", true);
        try { $r = askAgent($argv[1], is_array($d) ? $d : [], (float) ($argv[3] ?? 60)); }
        catch (Throwable $e) { $r = ["ok" => false, "error" => ["key" => get_class($e) . ": " . $e->getMessage()]]; }
        unset($r["state"]);
        echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
        exit(($r["ok"] ?? false) === true ? 0 : 1);' -- "$1" "$body" "${3:-60}"
}
hire() {
    php -r '
        $P = "/usr/local/emhttp/plugins/unraid-secretary-office";
        require "$P/src/bootstrap.php";
        try { $r = officeStaffAction("office.hire", ["desks" => array_slice($argv, 1)]); }
        catch (Throwable $e) { $r = ["ok" => false, "error" => $e->getMessage()]; }
        echo json_encode($r), PHP_EOL;
        exit(($r["ok"] ?? false) === true ? 0 : 1);' -- "$@"
}
wait_json() {       # wait_json <file> <jq test> <s>: until the file says so
    local i
    for ((i = 0; i < $3; i++)); do jq -e "$2" "$1" >/dev/null 2>&1 && return 0; sleep 1; done
    return 1
}
make_base() {
    local plan body st sh
    agent_start || { warn "the agent did not start on a fresh data folder"; return 1; }
    [[ -d $D/mailbox ]] || { warn "no mailbox in the fresh data folder"; return 1; }
    log "hire: $HIRE"
    hire $HIRE || return 1
    # Mr. Backupsy: a plan, then Apply with the default for everything, as the setup page sends it
    log "Mr. Backupsy: a plan"
    ask backup.setup_plan '{}' 60 >/dev/null || return 1
    st=$D/unraid-backup/state/setup-status.json
    sleep 2
    wait_json "$st" '.running != true and .mode == "plan" and .result != null and .result != "running"' 600 || { warn "the plan did not finish"; return 1; }
    # the page's look at the plan: on a fresh data folder the first one starts the plan anew (the engine's note isn't
    # there yet) and answers without one - looked at again once that plan is done
    local i
    for ((i = 0; i < 5; i++)); do
        ask backup.setup_get '{}' 60 | jq '.plan' > /tmp/uso-base-plan.json || return 1
        jq -e '(.P | type) == "object" and .O != null' /tmp/uso-base-plan.json >/dev/null && break
        log "Mr. Backupsy: the plan is made anew - waiting for it"
        sleep 3
        wait_json "$st" '.running != true and .mode == "plan" and .result != null and .result != "running"' 600 || { warn "the plan did not finish"; return 1; }
    done
    body=$(node "$TREE/tools/scenarios/plan-changes.mjs" /tmp/uso-base-plan.json --decisions "$BACKUP_PRESET") || { warn "no decisions from desk.js"; return 1; }
    rm -f /tmp/uso-base-plan.json
    log "Mr. Backupsy: Apply ($BACKUP_PRESET for everything, $(jq '.decisions | length' <<<"$body") keys)"
    ask backup.setup_apply "$body" 60 || return 1
    sleep 2
    wait_json "$st" '.running != true and .mode == "apply" and .result != null and .result != "running"' 900 || { warn "the apply did not finish"; return 1; }
    jq -e '.result == "ok" or .result == "warnings"' "$st" >/dev/null || { warn "the apply ended $(jq -r .result "$st")"; return 1; }
    if [[ -n $BACKUP_CRON ]]; then ask backup.schedule "$(jq -nc --arg c "$BACKUP_CRON" '{cron: $c}')" || return 1; fi
    # Ms. Moverelli: her settings as her page has them, with X and the shares of MOVERELLI_RULES (those there); no X:
    # hired, not set up
    if [[ -z $MOVERELLI_X ]]; then
        log "Ms. Moverelli: not set up (this base keeps Unraid's mover)"
    else
    ask moverelli.refresh >/dev/null || return 1
    body=$(jq -c --argjson x "$MOVERELLI_X" '.settings | .global.move_when_used_above = $x' "$D/moverelli.json") || return 1
    # MOVERELLI_RULES: <share>:<days> - a rule of its own moves that share's files only once they are that old (a row
    # with nothing of its own isn't kept: she saves it as no rule)
    local rule days
    for rule in $MOVERELLI_RULES; do
        sh=${rule%%:*} days=${rule#*:}
        [[ $days =~ ^[0-9]+$ && $rule == *:* ]] || { warn "Ms. Moverelli: rule «$rule» is not <share>:<days>"; return 1; }
        if [[ -f /boot/config/shares/$sh.cfg ]]; then
            body=$(jq -c --arg s "$sh" --argjson d "$days" '.shares[$s] = {skip: false, min_age: $d, move_when_used_above: null, files: [], patterns: []}' <<<"$body")
        else
            warn "Ms. Moverelli: no rule for $sh - the share is not there (the states' share_make makes it)"
        fi
    done
    ask moverelli.save "$(jq -nc --argjson s "$body" '{settings: $s}')" || return 1
    if [[ -n $MOVERELLI_CRON ]]; then ask moverelli.schedule "$(jq -nc --arg c "$MOVERELLI_CRON" '{cron: $c}')" || return 1; fi
    fi
    if [[ -n $DRILL ]]; then ask restore.drill_set "$(jq -nc --arg s "$DRILL" '{schedule: $s}')" || return 1; fi
    sleep 3
    agent_stop
    # kept: the data folder, the cron file it made, what it is
    [[ -d $DB ]] && mv -- "$DB" "$DB.aside-$STAMP"
    mkdir -p "$DB" && chmod 700 "$DB" || return 1
    tar -C "$D" -cpf "$DB/data.tar.new" . && mv "$DB/data.tar.new" "$DB/data.tar" || return 1
    cp -p "$CRON" "$DB/cron" 2>/dev/null || : > "$DB/cron"
    {
        echo "made=$(date '+%Y-%m-%d %H:%M:%S')"
        echo "host=$HOST"
        echo "office=$(sed -n "s/.*const OFFICE_VERSION = '\([^']*\)'.*/\1/p" "$P/src/bootstrap.php")"
        echo "engine=$(sed -n 's/^UB_VERSION="\([0-9.]*\)".*/\1/p' "$P/backup/lib/common.sh" | head -1)"
        echo "unraid=$(sed -n 's/^version="\(.*\)"$/\1/p' /etc/unraid-version)"
        echo "hire=$HIRE"
        echo "backup=$BACKUP_PRESET $BACKUP_CRON"
        echo "moverelli=X $MOVERELLI_X, rules: $MOVERELLI_RULES, $MOVERELLI_CRON"
        echo "drill=$DRILL"
    } > "$DB/manifest"
    log "base kept in $DB ($(du -sh "$DB/data.tar" | cut -f1))"
}
if ((make)); then
    shares_step             # the test shares and the apps there before the base is made (the plan knows them, she
    apps_step               # has her rule for uso-yes)
    step "1 the base made anew (--make)"
    if ((dry)); then
        log "would start the agent on a fresh data folder, hire $HIRE, plan + Apply Mr. Backupsy ($BACKUP_PRESET for everything),"
        log "would set schedules (backup $BACKUP_CRON, Ms. Moverelli $MOVERELLI_CRON), her X=$MOVERELLI_X and rules ($MOVERELLI_RULES), the drill $DRILL,"
        log "would keep it as $DB/data.tar + cron + manifest (an older base aside as $DB.aside-$STAMP)"
    else
        make_base && made=1 || { warn "the base could not be made - the office stays on a fresh data folder; the old one is $D.aside-$STAMP"; agent_start; exit 1; }
    fi
fi

# ---------------------------------------------------------------------------------------- 1b. the base data folder
if [[ -f $DB/data.tar ]] || ((dry && make)); then
    # (just made: the data folder is the base already)
    ((made)) || act "unpack the base into $D ($(sed -n 's/^made=//p' "$DB/manifest" 2>/dev/null || echo 'made now'))" \
        bash -c 'mkdir -p "$1" && tar -C "$1" -xpf "$2"' _ "$D" "$DB/data.tar"
    # CARRY names <folder>/<file that makes it real> (partner/pairs.json): the folder is carried from the newest data
    # folder set aside that has that file - never from one without it (2026-10-18: a failed --make's fresh folder had a
    # partner/ with only the door's log, and the pairing was gone)
    for c in $CARRY; do
        dir=${c%%/*}
        from=$(ls -d "$D".aside-*/"$c" 2>/dev/null | grep -E "\.aside-[0-9]{8}-[0-9]{6}$([[ $profile != default ]] && echo "(-$profile)?")/" | sort -r | head -1)
        from=${from%/"${c#*/}"}
        if [[ -n $from && $c == */* ]]; then
            act "carry $dir over from ${from%/*} (it has $c)" bash -c 'rm -rf -- "$1/$2" && cp -a -- "$3" "$1/$2"' _ "$D" "$dir" "$from"
        elif ((dry)); then
            log "would carry $dir over from the newest data folder set aside that has $c"
        else
            warn "nothing to carry: no data folder set aside has $c"
        fi
    done
    # a carried file keeps what a clock cell wrote under its clock (2026-10-20: held.json's `tried` 2026-11-08 after
    # R22 - Mr. Restori's own look waited until then, restore-partner.php's age < 0): a moment more than 10 min ahead
    # of now under `tried`, `looked` (null: their shape's «not yet» — the look is due) or `last_heard` (now: the answer was
    # real, only its clock was ahead — null would read «never heard», and B39's 6 h of silence had no «since», 2026-10-23)
    # is put right. The clock cells' undo can't do it: a guard that put the clock back, a cell killed half-way or another
    # branch's cell leaves them all the same
    for c in $CARRY; do
        dir=$D/${c%%/*}
        [[ -d $dir ]] || continue
        while IFS= read -r -d '' f; do
            jq -e --argjson lim "$(( $(date +%s) + 600 ))" \
                '[.. | objects | to_entries[] | select((.key | IN("tried", "looked", "last_heard")) and (.value | type) == "number" and .value > $lim)] | length > 0' \
                "$f" >/dev/null 2>&1 || continue
            act "drop the future times in ${f#"$D"/} ($(jq -c --argjson lim "$(( $(date +%s) + 600 ))" '[.. | objects | to_entries[] | select((.key | IN("tried", "looked", "last_heard")) and (.value | type) == "number" and .value > $lim) | "\(.key) \(.value | todate)"] | unique' "$f"))" \
                bash -c 'jq -c --argjson lim "$2" --argjson now "$3" '\''walk(if type == "object" then with_entries(if (.key | IN("tried", "looked", "last_heard")) and (.value | type) == "number" and .value > $lim then .value = (if .key == "last_heard" then $now else null end) else . end) else . end)'\'' "$1" >"$1.base-new" && chmod --reference="$1" "$1.base-new" && mv -- "$1.base-new" "$1"' \
                _ "$f" "$(( $(date +%s) + 600 ))" "$(date +%s)"
        done < <(find "$dir" -maxdepth 2 -name '*.json' -type f -print0 2>/dev/null)
    done
    if [[ -f $DB/cron ]] && ! cmp -s "$DB/cron" "$CRON"; then
        act "the plugin's cron file from the base (the old one aside)" bash -c '
            mkdir -p "$3" && { [[ -f $2 ]] && cp -p "$2" "$3/"; true; } && cp "$1" "$2.new" && mv "$2.new" "$2" && /usr/local/sbin/update_cron' \
            _ "$DB/cron" "$CRON" "$FLASH_ASIDE/$STAMP"
    else
        log "the plugin's cron file is the base's"
    fi
fi

# the profile the server is on from now (a reboot keeps the note: the profile's VMs stay too)
if ((!dry)); then
    if [[ $profile == default ]]; then rm -f "$PROFILE_NOTE"; else printf '%s\n' "$profile" > "$PROFILE_NOTE"; fi
fi

# 1c. the default reset takes a profile's objects away first (base-mixed.sh noted them on the flash): its VMs, then the
# shares they lay in — before step 2 looks at the shares
if ((!make)) && [[ $profile == default && -s ${MIXED_OBJECTS:-/nonexistent} ]]; then
    step "1c the mixed profile's objects taken away ($(cut -d' ' -f2 "$MIXED_OBJECTS" | paste -sd' ' -))"
    if ((dry)); then log "would take away: $(paste -sd' ' "$MIXED_OBJECTS")"
    else mixed_objects_remove || { warn "the mixed profile's objects are not all gone ($(paste -sd' ' "$MIXED_OBJECTS" 2>/dev/null))"; fails=$((fails + 1)); }; fi
fi

# ------------------------------------------------------------------------------------------------------- 2. shares
((make)) || shares_step

# --------------------------------------------------------------------------------------------- 3. engine leftovers
step "3 engine leftovers"
if command -v zfs >/dev/null 2>&1; then
    snaps=$(zfs list -H -t snapshot -o name 2>/dev/null | grep -E '@uso-(backup|plan)-' | grep -v '/UnraidSecretaryOffice-partners' | grep -v 'uso-wip-')
    n=$(grep -c . <<<"$snaps")
    if [[ -n $snaps ]]; then
        log "$n snapshot(s) @uso-backup-*/@uso-plan-* → @uso-aside-$STAMP-…"
        # OpenZFS 2.4.4 (Unraid 7.4.0): a snapshot renamed while the kernel still lists it for its automount (kept alive by
        # another mount: a container's copy, a mount by hand) panics the kernel at the next look under the new name (Tower
        # 2026-11-14; docs/DEVELOPMENT.md «Snapshot automounts»). So first every mount of these snapshots goes, in every mount
        # namespace (the host first: copies that only propagated from it go with it): automounts there (umount, through
        # nsenter in another namespace), the office's own under /mnt/addons/UnraidSecretaryOffice; one still mounted after
        # that is not renamed (a warning, counted).
        base_snap_mounts() {            # "<pid>\t<mountpoint>\t<snapshot>" of the snapshots in $1, each namespace once
            local p ns seen=' '
            for p in 1 $(ls /proc | grep -E '^[0-9]+$' | sort -n); do
                ns=$(readlink "/proc/$p/ns/mnt" 2>/dev/null) || continue
                [[ $seen == *" $ns "* ]] && continue
                seen+="$ns "
                awk -v pid="$p" 'NR == FNR { want[$0] = 1; next }
                    { for (i = 7; i <= NF && $i != "-"; i++); if ($(i + 1) == "zfs" && ($(i + 2) in want)) { gsub(/\\040/, " ", $5); print pid "\t" $5 "\t" $(i + 2) } }' \
                    "$1" "/proc/$p/mountinfo" 2>/dev/null
            done
        }
        snapfile=$(mktemp)
        printf '%s\n' "$snaps" >"$snapfile"
        held=
        if ((!dry)); then
            for pass in host others; do
                while IFS=$'\t' read -r pid mnt src; do
                    [[ -n $pid ]] || continue
                    [[ $pass == host ]] && [[ $pid != 1 ]] && continue
                    if [[ $mnt == */.zfs/snapshot/"${src#*@}" ]]; then
                        if [[ $pid == 1 ]]; then umount "$mnt"; else nsenter --mount="/proc/$pid/ns/mnt" umount "$mnt"; fi \
                            && log "unmounted $src at $mnt$([[ $pid == 1 ]] || echo " (namespace of pid $pid)")"
                    elif [[ $pid == 1 && $mnt == /mnt/addons/UnraidSecretaryOffice/* ]]; then
                        umount "$mnt" && log "unmounted $src at $mnt (the office's own)"
                    fi
                done < <(base_snap_mounts "$snapfile")
            done
            held=$(base_snap_mounts "$snapfile" | awk -F'\t' '{ print $3 }' | sort -u)
        fi
        rm -f "$snapfile"
        while read -r s; do
            ((dry)) && continue
            if grep -qxF -- "$s" <<<"$held"; then
                warn "not renamed: $s is still mounted ($(base_snap_mounts <(echo "$s") | awk -F'\t' '{ print $2 " (pid " $1 ")" }' | paste -sd' ' -))"
                fails=$((fails + 1))
                continue
            fi
            zfs rename "$s" "${s%@*}@uso-aside-$STAMP-${s#*@}" || { warn "could not rename $s"; fails=$((fails + 1)); }
        done <<<"$snaps"
        ((dry)) && log "would rename them: $(head -3 <<<"$snaps" | tr '\n' ' ')…"
    else
        log "no @uso-backup-*/@uso-plan-* snapshots"
    fi
fi
# btrfs: the engine snapshots a whole pool or disk as /mnt/<x>/.btrfs-snap/<run> (a read-only subvolume, not in a
# share - the share loop below never sees it). Each set aside to /mnt/<x>/.uso-base-aside/<stamp>/btrfs-snap/<run>:
# read-only lifted for the move (a subvolume moved to another folder has its «..» rewritten), set again after. A
# leftover of a clock cell (B19's 02:59 twice) makes the next run of that minute refuse (fix-backup-run-ef, 2026-10-20)
if command -v btrfs >/dev/null 2>&1; then
    nb=0
    for r in $(roots); do
        [[ -d $r/.btrfs-snap ]] || continue
        for x in "$r"/.btrfs-snap/*; do
            [[ -d $x && ! -L $x ]] || continue
            n=$(basename "$x")
            [[ $n =~ ^[0-9]{8}-[0-9]{4}$ ]] || { warn "$x is not one of the engine's snapshots - left"; continue; }
            nb=$((nb + 1))
            act "set aside the engine's btrfs snapshot $x → $r/.uso-base-aside/$STAMP/btrfs-snap/$n" bash -c '
                mkdir -p "$2" && ro=$(btrfs property get -ts "$1" ro 2>/dev/null) && btrfs property set -ts "$1" ro false &&
                { mv -- "$1" "$2/" || { [[ $ro == ro=true ]] && btrfs property set -ts "$1" ro true; exit 1; }; } &&
                { [[ $ro != ro=true ]] || btrfs property set -ts "$2/$(basename "$1")" ro true; }' _ "$x" "$r/.uso-base-aside/$STAMP/btrfs-snap"
        done
    done
    ((nb)) || log "no engine btrfs snapshots of a pool or disk"
fi
place_share=$(sed -n 's/^dumps_share *= *//p' "$D/unraid-backup/settings.ini" "$D.aside-$STAMP/unraid-backup/settings.ini" 2>/dev/null | head -1)
found=0
for r in $(roots); do
    for sroot in "$r"/*; do
        [[ -d $sroot ]] || continue
        s=$(basename "$sroot")
        [[ $s == uso-wip-* || $s == .* ]] && continue
        # the backup place's parts
        if [[ -n $place_share && $s == "$place_share" ]]; then
            for part in apps vms server flash; do
                [[ -e $sroot/backup/$part ]] && { aside_in "$sroot" "backup/$part"; found=$((found + 1)); }
            done
        fi
        # everything else the engine, Mr. Restori, Ms. Dustdevil or a drill leaves (not in the office's own data folders,
        # not in what base.sh set aside before, not inside a uso-wip-* folder)
        while IFS= read -r -d '' x; do
            rel=${x#"$sroot"/}
            case /$s/$rel in
                */.uso-base-aside/*|*/UnraidSecretaryOffice/data|*/UnraidSecretaryOffice/data/*|*/UnraidSecretaryOffice/data.*|*/uso-wip-*) continue ;;
            esac
            aside_in "$sroot" "$rel"
            found=$((found + 1))
        done < <(find "$sroot" -xdev -maxdepth 4 \( -name .uso-base-aside -o -name 'uso-wip-*' -o -path '*/UnraidSecretaryOffice/data*' \) -prune -o \
                 \( -name '.uso-backup*' -o -name '.btrfs-snap' -o -name '.UnraidSecretaryOffice-trash' -o -name '_UnraidSecretaryOffice-trash' \
                    -o -name '*.aside-[0-9]*' -o -name '*.restored-[0-9]*' -o -name '.uso-drill-*' \) -prune -print0 2>/dev/null)
        # *.partial: only near the top (an app's own .partial files deep in appdata are its business)
        while IFS= read -r -d '' x; do
            aside_in "$sroot" "${x#"$sroot"/}"
            found=$((found + 1))
        done < <(find "$sroot" -xdev -maxdepth 3 \( -name .uso-base-aside -o -name 'uso-wip-*' \) -prune -o -name '*.partial' -print0 2>/dev/null)
    done
done
((found)) || log "no leftovers in the shares"

# -------------------------------------------------------------------------------------------------- 4. apps, 5. VMs
((make)) || apps_step
# 5b. a profile's objects (base-$profile.sh): made for it (the default reset took them away before step 2)
if ((!make)); then
    if [[ $profile != default ]] && declare -F "${profile}_objects_ensure" >/dev/null; then
        step "5b the $profile profile's objects"
        if ((dry)); then log "would make the $profile profile's objects (base-$profile.sh)"
        else "${profile}_objects_ensure" || { warn "the $profile profile's objects are not all there"; fails=$((fails + 1)); }; fi
    fi
fi

# ------------------------------------------------------------------------------------------------------- 6. Unraid
step "6 Unraid"
mover=$(tr -d '\r' < /boot/config/share.cfg | sed -n 's/^shareMoverSchedule="\(.*\)"$/\1/p')
if [[ $mover == "$MOVER_SCHEDULE" ]]; then log "Unraid's mover schedule as the base: «$mover»"
elif real_fn unraid_schedule_set; then act "Unraid's mover schedule «$mover» → «$MOVER_SCHEDULE»" unraid_schedule_set "$MOVER_SCHEDULE"
else warn "Unraid's mover schedule is «$mover», the base «$MOVER_SCHEDULE» (left: needs unraid_schedule_set)"; fi
ls /var/log/plugins/ 2>/dev/null | grep -qiE 'mover.tuning' && warn "Mover Tuning is installed (the base has none - tuning_remove)"
ls /boot/config/plugins/user.scripts/scripts 2>/dev/null | grep -q . && warn "User Scripts has scripts (the base has none): $(ls /boot/config/plugins/user.scripts/scripts | tr '\n' ' ')"
if [[ $(sed -n 's/^mdResync="\(.*\)"$/\1/p' /var/local/emhttp/var.ini) != 0 ]]; then
    if real_fn parity_stop; then act "stop the parity check" parity_stop; else warn "a parity check runs (left: needs parity_stop)"; fi
else log "no parity check"; fi
asleep=$(awk -F= '/^\[/{n=$0} /^spundown="1"/{print n}' /var/local/emhttp/disks.ini | tr -d '[]"' | tr '\n' ' ')
if [[ -n $asleep ]]; then act "spin up the disks asleep: $asleep" /usr/local/sbin/emcmd cmdSpinupAll=apply
else log "every disk spun up"; fi
pgrep -x ntpd >/dev/null && log "ntpd runs" || warn "ntpd does not run (the clock is not from NTP)"
# Docker's «Host access to custom networks» stays off on the test VMs (no scenario needs it): on, Unraid's rc.docker adds
# `default via <gw> dev shim-br0 metric 0` ahead of br0's, and replies to the owner's VPN go out the shim and are lost
# (tower-repair, 2026-10-26). Said, never switched here (Docker settings, or docker.cfg with Docker stopped)
if [[ $(tr -d '\r' < /boot/config/docker.cfg 2>/dev/null | sed -n 's/^DOCKER_ALLOW_ACCESS="\(.*\)"$/\1/p') == yes ]] \
    || ip -4 route show default 2>/dev/null | grep -q 'dev shim-'; then
    warn "Docker's host access to custom networks is on ($(ip -4 route show default | grep -c 'dev shim-') shim default route(s)) - the base has it off: switch it off in Docker's settings"
else log "Docker's host access to custom networks is off (one default route: br0's)"; fi
lt=$(readlink /etc/localtime)
[[ $lt == "$LOCALTIME" ]] && log "time zone as the base: $lt ($(date +%Z))" || warn "time zone $lt, the base $LOCALTIME"
nu=$(ls /tmp/notifications/unread 2>/dev/null | wc -l)
if ((nu)); then
    act "archive $nu unread notification(s) (Unraid's notify archive)" bash -c \
        'for f in /tmp/notifications/unread/*; do /usr/local/emhttp/webGui/scripts/notify archive "$(basename "$f")" >/dev/null 2>&1; done; true'
else log "no unread notifications"; fi

# a scenario's stash with files left by an undo that failed: the reset just made the server base again, so it is moot -
# set aside beside it (<name>.stash-stale-<stamp>), or that scenario's next run is «dirty in 0 s» (scenario_begin)
for st in /tmp/uso-keep/*/stash; do
    [[ -d $st && $st != /tmp/uso-keep/_lib/stash ]] || continue
    [[ -n $(find "$st" -type f -print -quit 2>/dev/null) ]] || continue
    act "set aside the stash an undo left: $st → ${st%/stash}.stash-stale-$STAMP" mv -- "$st" "${st%/stash}.stash-stale-$STAMP"
done

# ------------------------------------------------------------------------------------------ 7. at work and verified
step "7 the agent, the check"
if ((dry)); then
    log "would start the agent and wait for its heartbeat"
else
    act "start the agent" agent_start || warn "no heartbeat after 90 s"
    # quiet before the base counts: what the agent starts on its first looks (a plan made anew - the engine's note, the
    # partnerships carried over) finished, at most 5 min
    sleep 5
    q=$SECONDS
    while pgrep -f "$JOBS" >/dev/null 2>&1 && ((SECONDS - q < 300)); do sleep 2; done
    if pgrep -f "$JOBS" >/dev/null 2>&1; then warn "a job of the office still runs after 5 min: $(pgrep -af "$JOBS" | head -1 | cut -c1-120)"; fails=$((fails + 1))
    elif ((SECONDS - q > 1)); then log "the agent's first jobs done in $((SECONDS - q)) s ($(grep -c 'started via at' "$D/agent.log" 2>/dev/null) started: $(grep 'started via at' "$D/agent.log" 2>/dev/null | tail -1 | cut -c21-140))"
    else log "the office is quiet"; fi
    # a profile's last steps with the agent at work (Tower's mixed: its running VM, the partner's answer)
    if [[ $profile != default ]] && declare -F "${profile}_after_agent" >/dev/null; then
        "${profile}_after_agent" || warn "the $profile profile is not whole (said above)"
    fi
fi
# the base's own checks: the standard set without the page's truth (INV-PAGE, INV-BUBBLE, INV-TRUTH) — a known product
# finding belongs in the scenarios and must never fail a reset (coordinator, 2026-10-18)
base_checks() { local i; for i in "${CHECK_STANDARD[@]}"; do [[ $i == INV-PAGE || $i == INV-BUBBLE || $i == INV-TRUTH ]] || printf '%s ' "$i"; done; }
if real_fn scenario_begin && real_fn check && real_fn scenario_end; then
    if ((dry)); then log "would run check standard against the base (lib.sh)"
    else
        # as a scenario that only looks: the «before» now, the desks' fresh looks, then the standard set against it
        ( export USO_SC_OUT=${USO_SC_OUT:-/tmp/uso-scenarios/base}; scenario_begin office-base-verify && snap_before \
            && for desk in backup restore moverelli; do ask "$desk.refresh" '{}' 120 >/dev/null; done; check $(base_checks); scenario_end ) \
            && log "check standard: green" || { warn "check standard against the base is red - the base is not clean"; fails=$((fails + 1)); }
    fi
else
    log "check standard: pending - lib.sh's checks are not there yet (H1)"
fi
# the base's plan: made anew as the setup's tour makes it, its change list (plan-changes.mjs, the Apply dialog's) exactly
# the base's known one (base/<host>/plan-changes.known) - anything else, or anything missing, and the base is not clean
known=$BASE/plan-changes.known
[[ $profile != default && -f $BASE/plan-changes.$profile.known ]] && known=$BASE/plan-changes.$profile.known
if ((dry)); then
    log "would make Mr. Backupsy's plan anew and compare its change list with $(basename "$BASE")/plan-changes.known"
elif ! command -v node >/dev/null 2>&1; then
    log "plan check: pending - no node on this VM (the runner's Mac-side check)"
else
    st=$D/unraid-backup/state/setup-status.json
    # only a plan made after this ask counts: the base's data.tar holds a finished plan (status and setup-plan.json of the
    # day it was made) - waiting for «a plan is done» alone read that one whenever the new plan started late
    asked=$(date +%s)
    fresh=".running != true and .mode == \"plan\" and .result != null and (.started // 0) >= $asked"
    # the page's look (setup_get) may start the plan anew once more (as in make_base): looked at until the plan is fresh
    fresh_plan() {
        local i
        ask backup.setup_plan '{}' 60 >/dev/null && wait_json "$st" "$fresh" 600 || return 1
        for ((i = 0; i < 5; i++)); do
            ask backup.setup_get '{}' 60 | jq '.plan' > /tmp/uso-base-plan.json || return 1
            jq -e --argjson a "$asked" '(.P | type) == "object" and (.time // 0) >= $a' /tmp/uso-base-plan.json >/dev/null && return 0
            sleep 3
            wait_json "$st" "$fresh" 600 || return 1
        done
        return 1
    }
    if fresh_plan \
        && got=$(node "$TREE/tools/scenarios/plan-changes.mjs" /tmp/uso-base-plan.json "$D/unraid-backup/settings.ini" | jq -r '.[].key' | sort); then
        want=$(listed "$known" | sort)
        if [[ $got == "$want" ]]; then
            log "plan check: the change list is the base's known one ($( [[ -n $want ]] && echo "$(grep -c . <<<"$want") keys" || echo 'none'))"
        else
            warn "plan check: the change list differs from $(basename "$BASE")/plan-changes.known - $(diff <(grep . <<<"$want") <(grep . <<<"$got") | grep '^[<>]' | tr '\n' ' ' | cut -c1-300)"
            fails=$((fails + 1))
        fi
    else
        warn "plan check: no plan to compare (setup_plan / setup_get / plan-changes failed)"
        fails=$((fails + 1))
    fi
    rm -f /tmp/uso-base-plan.json
fi

echo
if ((dry)); then log "dry run: nothing changed ($((SECONDS - T0)) s)"
elif ((fails)); then log "done in $((SECONDS - T0)) s - $fails step(s) FAILED"
else log "done in $((SECONDS - T0)) s"; fi
exit $((fails ? 1 : 0))
