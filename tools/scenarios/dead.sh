#!/bin/bash
# The release test «server dead», first version: offer only (README.md, «Server dead»). Runs on the Mac and drives two
# test servers: Tower plays the server that dies, USOTest4 the new one, made empty for the time of the test.
#
#   dead.sh all <commit>         the whole test with that commit's tree (a tag, a branch, a commit of this repository)
#   dead.sh room [<point>]       the room alone: in, and out again. With a point (see dead-selftest.php) «enter» is killed there
#                                with SIGKILL, then left: the forced interruption. «leave:<point>» kills «leave» there instead
#   dead.sh look                 may it start? on both servers; changes nothing but a folder of its own in /tmp, removed again
#   dead.sh status               what is open on both servers
#   dead.sh leave                both servers back as before, after whatever was cut off
#   dead.sh check <run folder>   the verdict once more from what a run kept
#   dead.sh selftest             without a server: php dead-selftest.php
#
# Exit codes, for a release step: 0 passed · 1 red · 2 not run (refused, busy, not reachable, the test itself broke: no
# verdict) · 3 a server is not back as before, whatever the verdict was: look at it, then «dead.sh leave». Only 0 is green.
#
# What a run keeps lies in $USO_DEAD_RUNS (default: the briefs folder's scenarios/dead) - never a secret: the repository
# password and the keys are made anew for each run and are only in this process and in the test's own containers.
set -u
here=$(cd "$(dirname "$0")" && pwd)
repo=$(cd "$here/../.." && pwd)
. "$here/tower-lock.sh"
OLD=uso-test;  OLD_IP=$(sed -n 's/^TOWER_IP=\([0-9.]*\).*/\1/p' "$here/lib.sh" | head -1)
NEW=uso-test4; NEW_IP=$(sed -n 's/^TEST4_IP=\([0-9.]*\).*/\1/p' "$here/lib.sh" | head -1)
RUNS=${USO_DEAD_RUNS:-$HOME/Claude/UnraidSecretaryOffice-briefs/scenarios/dead}
WANT=app:uso-dead-db,vm:uso-vm-plain
JROOM=/boot/config/plugins/uso-dead
TOOLS=/tmp/uso-dead-tools
ROOMDIR=/tmp/uso-dead-new
LEAVE=$JROOM/dead-room.php                             # the copy that entered; «dead.sh leave» takes this checkout's: it may hold the repair

say() { printf '%s %s\n' "$(date +%T)" "$*"; }
on() { local h=$1; shift; ssh -o BatchMode=yes -o ConnectTimeout=10 -o ServerAliveInterval=15 -o ServerAliveCountMax=8 "$h" "$@"; }
end() { say "$2"; exit "$1"; }

# what must happen at the end, whatever happened before: the room first (a whole server is parked), then the old one
open_room='' open_old='' open_target='' locks=''
finish() {
    local rc=$? bad=''
    trap - EXIT INT TERM HUP
    trap '' INT HUP
    [[ -n $open_room ]] && { leave_room || bad=1; }
    [[ -n $open_old ]] && { on "$OLD" "bash $TOOLS/dead-old.sh undo" || bad=1; }
    [[ -n $open_target ]] && { on "$OLD" "bash $TOOLS/dead-old.sh undo-target" || bad=1; }
    if [[ -z $bad ]]; then
        [[ $locks == *old* ]] && on "$OLD" "rm -rf $TOOLS"
        [[ $locks == *new* ]] && on "$NEW" "rm -rf $ROOMDIR $TOOLS"
    fi
    [[ $locks == *new* ]] && lock_drop "$(host_lock $NEW)"
    [[ $locks == *old* ]] && lock_drop "$(host_lock $OLD)"
    if [[ -n $bad ]]; then say "A SERVER IS NOT BACK AS BEFORE (the verdict was exit $rc): dead.sh status, then dead.sh leave"; exit 3; fi
    case $rc in 0|1|2|3) exit "$rc" ;; *) exit 2 ;; esac
}
leave_room() {
    local i rc=3
    for ((i = 0; i < 30; i++)); do
        on "$NEW" "if [ -f $JROOM/dead-room.php ]; then php $LEAVE leave; else echo 'no journal: nothing is parked'; fi"; rc=$?
        ((rc == 0)) && { open_room=''; return 0; }
        case $rc in 255|2) sleep 20 ;; *) break ;; esac  # the connection broke, or an enter that outlived its connection is still at work
    done
    return 1
}
locks_take() {      # old new | new
    local h
    for h in "$@"; do
        if [[ $h == old ]]; then lock_take "$(host_lock $OLD)" 'server dead' "$OLD" 0; else lock_take "$(host_lock $NEW)" 'server dead' "$NEW" 0; fi \
            || end 2 "NOT RUN: $TOWER_WHY"
        locks="$locks $h"
    done
}
send() {            # <host> <folder> <file…>
    local h=$1 d=$2; shift 2
    on "$h" "rm -rf $d && mkdir -m 700 $d" && COPYFILE_DISABLE=1 tar --no-xattrs -C "$here" -cf - "$@" | on "$h" "tar -C $d -xf -"
}
send_tree() { git -C "$repo" archive --format=tar "$3" | on "$1" "mkdir -p $2/tree && tar -C $2/tree -xf -"; }

room_tools() { send "$NEW" "$ROOMDIR" dead-room.php dead-new.sh states-common.sh states-shares.sh ask.php; }
look() {
    local rc=0
    if [[ $1 == *old* ]]; then say "$OLD:"; send "$OLD" "$TOOLS" dead-old.sh && on "$OLD" "bash $TOOLS/dead-old.sh check $OLD_IP" || rc=2; fi
    say "$NEW:"; room_tools && on "$NEW" "php $ROOMDIR/dead-room.php check --ip $NEW_IP" || rc=2
    return $rc
}

room() {
    local point=${1:-} rc
    locks_take new
    room_tools || end 2 "NOT RUN: $NEW not reachable"
    on "$NEW" "php $ROOMDIR/dead-room.php check --ip $NEW_IP" || end 2 "NOT RUN: $NEW is not free"
    open_room=1
    if [[ -n $point && $point != leave:* ]]; then
        say "enter, killed at $point"
        on "$NEW" "USO_DEAD_KILL=$point php $ROOMDIR/dead-room.php enter --ip $NEW_IP --wall $OLD_IP --port 9010"; rc=$?
        ((rc == 137 || rc == 255)) || say "note: enter ended with $rc, it was not killed"        # ssh says 255 for a command that died of a signal
    else
        on "$NEW" "php $ROOMDIR/dead-room.php enter --ip $NEW_IP --wall $OLD_IP --port 9010"; rc=$?
        ((rc == 0)) || { open_room=$([[ $rc == 2 ]] || echo 1); end $((rc == 2 ? 2 : 1)) "enter ended with $rc"; }
        if [[ $point == leave:* ]]; then say "leave, killed at ${point#leave:}"; on "$NEW" "USO_DEAD_KILL=${point#leave:} php $JROOM/dead-room.php leave"; say "leave ended with $?"; fi
    fi
    on "$NEW" "php $JROOM/dead-room.php status | head -60"
    leave_room || end 3 "the room was not left"
    end 0 "the room: in and out, everything as before"
}

all() {
    local commit run rc rpw key sec dpw from=$SECONDS r
    commit=$(git -C "$repo" rev-parse --verify -q "$1^{commit}") || end 2 "NOT RUN: no commit $1 here"
    command -v node >/dev/null && command -v openssl >/dev/null || end 2 "NOT RUN: node or openssl is missing"
    run=$RUNS/$(date +%Y%m%d-%H%M)-${commit:0:8}
    mkdir -p "$run/claim" "$run/offer" || end 2 "NOT RUN: no folder $run"
    exec > >(tee "$run/log.txt") 2>&1
    say "server dead, offer only: $1 = $(git -C "$repo" log -1 --format='%h %s' "$commit")"
    locks_take old new
    look 'old new' || end 2 "NOT RUN: a server is not free"

    rpw=$(openssl rand -hex 24); key=USODEAD$(openssl rand -hex 7 | tr a-f A-F | cut -c1-13); sec=$(openssl rand -hex 20); dpw=$(openssl rand -hex 16)
    say "== the old server"
    send_tree "$OLD" "$TOOLS" "$commit" || end 2 "NOT RUN: the tree did not reach $OLD"
    open_old=1 open_target=1
    printf '%s\n%s\n%s\n%s\n' "$rpw" "$key" "$sec" "$dpw" | on "$OLD" "bash $TOOLS/dead-old.sh run $OLD_IP $TOOLS/tree"; rc=$?
    on "$OLD" "cd /tmp/uso-dead-old 2>/dev/null && tar -cf - claim \$(ls plan.out apply.out run.out 2>/dev/null)" | tar -C "$run" -xf - 2>/dev/null
    ((rc == 2)) && open_old='' open_target=''           # refused: nothing was made, nothing is undone
    ((rc == 0)) || end 2 "NOT RUN: the backup on the old server failed ($rc) - the tree's own fault or the test's: $run"
    on "$OLD" "bash $TOOLS/dead-old.sh undo" || { disturbed "$run"; end 3 "the old server is not as before"; }
    open_old=''

    say "== the new server"
    on "$NEW" "bash $ROOMDIR/dead-new.sh images $ROOMDIR/kopia.tar" && send_tree "$NEW" "$ROOMDIR" "$commit" || end 2 "NOT RUN: $NEW was not prepared"
    open_room=1
    on "$NEW" "php $ROOMDIR/dead-room.php enter --ip $NEW_IP --wall $OLD_IP --port 9010"; rc=$?
    ((rc == 2)) && open_room=''
    ((rc == 0)) || end 2 "NOT RUN: the room was not entered ($rc)"
    on "$NEW" "bash $ROOMDIR/dead-new.sh bare $ROOMDIR/kopia.tar"; rc=$?
    ((rc == 0)) && { printf '%s\n%s\n%s\n' "$rpw" "$key" "$sec" | on "$NEW" "bash $ROOMDIR/dead-new.sh place $OLD_IP"; rc=$?; }
    ((rc == 0)) && { on "$NEW" "bash $ROOMDIR/dead-new.sh office"; rc=$?; }
    on "$NEW" "cd $ROOMDIR && tar -cf - out" | tar -C "$run/offer" --strip-components 1 -xf - 2>/dev/null
    on "$NEW" "cd $JROOM && tar -cf - before-live.json before-quiet.json \$(ls s0*.json)" > "$run/room-journal.tar"
    leave_room || say "$NEW IS NOT BACK AS BEFORE: the verdict comes first, then it is tried once more"         # open_room stays set: finish() leaves again and ends with 3
    disturbed "$run"
    ((rc == 1)) && end 1 "RED: the guide did not lead to an office that can be asked - $run"
    ((rc == 0)) || end 2 "NOT RUN to its end ($rc): $run"

    say "== claim against offer"
    for r in move apps vms; do
        node "$here/page.mjs" --states "$run/offer/states" "restore/$r" --lang en --tree "$commit" --json > "$run/offer/page-$r.json" 2> "$run/offer/page-$r.err" || say "page $r: $(tail -1 "$run/offer/page-$r.err")"
    done
    check "$run" $(((SECONDS - from) / 60)); rc=$?
    say "kept in $run"
    exit $rc
}
# others' tests on the old server: looked for once the new one is done, whatever came of it
disturbed() {
    on "$OLD" "bash $TOOLS/dead-old.sh foreign" > "$1/disturbed.txt" 2>&1 || echo "could not be looked at" >> "$1/disturbed.txt"
    [[ -s $1/disturbed.txt ]] && say "DISTURBED: see $1/disturbed.txt"
    return 0
}
check() {
    [[ -f $1/offer/versions.txt ]] && cat "$1/offer/versions.txt"
    node "$here/dead-compare.mjs" --claim "$1/claim" --offer "$1/offer" --want "$WANT" --minutes "${2:-?}" | tee "$1/report.txt"
    local rc=${PIPESTATUS[0]}
    if [[ ! -f $1/disturbed.txt ]]; then echo "foreign tests on the old server: not looked at" | tee -a "$1/report.txt"; elif [[ -s $1/disturbed.txt ]]; then { echo "DISTURBED: others' tests were seen on the old server during this run - run it again before it counts:"; sed 's/^/  /' "$1/disturbed.txt"; } | tee -a "$1/report.txt"; else echo "undisturbed: no foreign test was seen on the old server" | tee -a "$1/report.txt"; fi
    return "$rc"
}

trap finish EXIT
trap 'exit 2' INT TERM HUP
case ${1:-} in
    all) all "${2:?a commit}" ;;
    room) room "${2:-}" ;;
    look) locks_take old new; look 'old new'; exit $? ;;
    status)
        say "$NEW:"; on "$NEW" "if [ -f $JROOM/dead-room.php ]; then php $JROOM/dead-room.php status; else echo 'nothing is parked'; fi"
        say "$OLD:"; on "$OLD" "if [ -d /boot/config/plugins/uso-dead-old ]; then ls -l /boot/config/plugins/uso-dead-old; else echo 'nothing is open'; fi" ;;
    leave)
        locks_take old new
        open_room=1
        room_tools && LEAVE=$ROOMDIR/dead-room.php
        send "$OLD" "$TOOLS" dead-old.sh || end 3 "$OLD is not reachable"
        open_old=1 open_target=1; exit 0 ;;
    check) check "${2:?run folder}" ;;
    selftest) php "$here/dead-selftest.php" "${@:2}" ;;
    *) awk 'NR > 1 { if (!/^#/) exit; sub(/^# ?/, ""); print }' "$0"; exit 2 ;;
esac
