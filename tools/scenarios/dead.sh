#!/bin/bash
# The release test «server dead» (README.md, «Server dead»). Runs on the Mac and drives two
# test servers: Tower plays the server that dies, USOTest4 the new one, made empty for the time of the test.
#
#   dead.sh all <commit> [<1-4>] the whole test with that commit's tree (a tag, a branch, a commit of this repository). The number:
#                                how the user's rule that keeps some dumps at home is written; default: another one each day
#   dead.sh room [<point>]       the room alone: in, and out again. With a point (see dead-selftest.php) «enter» is killed there
#                                with SIGKILL, then left: the forced interruption. «leave:<point>» kills «leave» there instead
#   dead.sh hold <commit> [<HH:MM>]   no verdict: the old server as in «all», then the room stays open for a person who plays the
#                                owner of the dead server, until they are done or until that time (default 02:15). See README.md,
#                                «A room for a person». Prints READY and the person's folder
#   dead.sh vm-disk              once: the disk of the VM that boots, fetched from Alpine's site and prepared on the old server
#   dead.sh look                 may it start? on both servers; changes nothing but a folder of its own in /tmp, removed again
#   dead.sh status               what is open on both servers
#   dead.sh leave                both servers back as before, after whatever was cut off
#   dead.sh check <run folder>   the verdict once more from what a run kept
#   dead.sh runs                 where the runs are kept (for tools/release.sh)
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
. "$here/../release-lib.sh"                            # what a run leaves for the release step (rl_dead_put, rl_dead_hash)
OLD=uso-test;  OLD_IP=$(sed -n 's/^TOWER_IP=\([0-9.]*\).*/\1/p' "$here/lib.sh" | head -1)
NEW=uso-test4; NEW_IP=$(sed -n 's/^TEST4_IP=\([0-9.]*\).*/\1/p' "$here/lib.sh" | head -1)
RUNS=${USO_DEAD_RUNS:-$HOME/Claude/UnraidSecretaryOffice-briefs/scenarios/dead}
WANT=app:uso-dead-db,vm:uso-vm-plain                  # the small set; the claim's expect.json names the rest
JROOM=/boot/config/plugins/uso-dead
TOOLS=/tmp/uso-dead-tools
ROOMDIR=/tmp/uso-dead-new
LEAVE=$JROOM/dead-room.php                             # the copy that entered; «dead.sh leave» takes this checkout's: it may hold the repair

say() { printf '%s %s\n' "$(date +%T)" "$*"; }
on() { local h=$1; shift; ssh -o BatchMode=yes -o ConnectTimeout=10 -o ServerAliveInterval=15 -o ServerAliveCountMax=8 "$h" "$@"; }
word='' result=''                                      # the last word of a run; its folder, once «all» has begun to keep a result
end() { word=$2; say "$2"; exit "$1"; }
keep_result() {     # <exit code> <what>: the one line a release step believes. Uses what all() set
    local q=unknown
    [[ -f $result/disturbed.txt ]] && { [[ -s $result/disturbed.txt ]] && q=disturbed || q=undisturbed; }
    rl_dead_put "$result" "$r_hash" "$r_when" "$1" "$r_commit" "$q" "$r_shape" "$2" || say "note: no result was kept in $result: this run counts for nothing"
}

# what must happen at the end, whatever happened before: the room first (a whole server is parked), then the old one
open_room='' open_old='' open_target='' locks='' compose=''
finish() {
    local rc=$? bad=''
    trap - EXIT INT TERM HUP
    trap '' INT HUP
    owner_off
    [[ -n $open_room ]] && { leave_room || bad=1; }
    [[ -n $open_old ]] && { on "$OLD" "bash $TOOLS/dead-old.sh undo" || bad=1; }
    [[ -n $open_target ]] && { on "$OLD" "bash $TOOLS/dead-old.sh undo-target" || bad=1; }
    [[ -n $compose && $compose == */uso-dead-compose.* ]] && rm -rf "${compose:?}"
    if [[ -z $bad ]]; then
        [[ $locks == *old* ]] && on "$OLD" "rm -rf $TOOLS"
        [[ $locks == *new* ]] && on "$NEW" "rm -rf $ROOMDIR $TOOLS"
    fi
    [[ $locks == *new* ]] && lock_drop "$(host_lock $NEW)"
    [[ $locks == *old* ]] && lock_drop "$(host_lock $OLD)"
    case $rc in 0|1|2|3) ;; *) rc=2 ;; esac
    [[ -n $bad ]] && { say "A SERVER IS NOT BACK AS BEFORE (the verdict was exit $rc): dead.sh status, then dead.sh leave"; word="a server is not back as before; the verdict was exit $rc${word:+: $word}"; rc=3; }
    [[ -n $result ]] && keep_result "$rc" "${word:-ended without a word}"
    exit "$rc"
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
send_compose() { on "$1" "cat > $2/docker-compose && chmod 755 $2/docker-compose && $2/docker-compose version" < "$compose/docker-compose"; }      # <host> <folder>
send_tree() { git -C "$repo" archive --format=tar "$3" | on "$1" "mkdir -p $2/tree && tar -C $2/tree -xf -"; }

room_tools() { send "$NEW" "$ROOMDIR" dead-room.php dead-new.sh dead-probe.sh dead-vm.sh dead-hands.sh dead-web.php states-common.sh states-shares.sh ask.php; }
look() {
    local rc=0
    if [[ $1 == *old* ]]; then say "$OLD:"; send "$OLD" "$TOOLS" dead-old.sh dead-probe.sh dead-vm.sh && on "$OLD" "bash $TOOLS/dead-old.sh check $OLD_IP" || rc=2; fi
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

# the old server: the set made, backed up, its claim kept, the server put back; the bucket stays. Uses run, commit and the secrets of its caller
old_side() {        # [<shape>]: the whole set; without: the small one
    local rc
    rpw=$(openssl rand -hex 24); key=USODEAD$(openssl rand -hex 7 | tr a-f A-F | cut -c1-13); sec=$(openssl rand -hex 20); dpw=$(openssl rand -hex 16)
    say "== the old server"
    send_tree "$OLD" "$TOOLS" "$commit" || end 2 "NOT RUN: the tree did not reach $OLD"
    open_old=1 open_target=1
    printf '%s\n%s\n%s\n%s\n' "$rpw" "$key" "$sec" "$dpw" | on "$OLD" "bash $TOOLS/dead-old.sh run $OLD_IP $TOOLS/tree ${1:-0}"; rc=$?
    on "$OLD" "cd /tmp/uso-dead-old 2>/dev/null && tar -cf - claim \$(ls plan.out apply.out run.out 2>/dev/null)" | tar -C "$run" -xf - 2>/dev/null
    ((rc == 2)) && open_old='' open_target=''           # refused: nothing was made, nothing is undone
    ((rc == 0)) || end 2 "NOT RUN: the backup on the old server failed ($rc) - the tree's own fault or the test's: $run"
    on "$OLD" "bash $TOOLS/dead-old.sh undo" || { disturbed "$run"; end 3 "the old server is not as before"; }
    open_old=''
}
all() {
    local commit run rc rpw key sec dpw from=$SECONDS r shape=${2:-$((10#$(date +%j) % 4 + 1))}
    [[ $shape == [1-4] ]] || end 2 "NOT RUN: the rule's shape is a number from 1 to 4"
    commit=$(git -C "$repo" rev-parse --verify -q "$1^{commit}") || end 2 "NOT RUN: no commit $1 here"
    command -v node >/dev/null && command -v openssl >/dev/null || end 2 "NOT RUN: node or openssl is missing"
    run=$RUNS/$(date +%Y%m%d-%H%M)-${commit:0:8}
    mkdir -p "$run/claim" "$run/offer" || end 2 "NOT RUN: no folder $run"
    exec > >(tee "$run/log.txt") 2>&1
    # kept from the start as «not ended»: a run that is cut off hard counts as none, not as the one before it
    r_hash=$(t=$(rl_tree "$repo") && rl_dead_hash "$repo" "$commit" "$t") || { r_hash=-; say "note: no hash of the inputs: a release can't take this run"; }
    r_when=$(date '+%Y-%m-%d %H:%M:%S') r_commit=${commit:0:12} r_shape=$shape result=$run
    rm -f "${run:?}/disturbed.txt" "${run:?}/report.txt"; keep_result 2 'not ended'
    say "server dead, rule shape $shape: $1 = $(git -C "$repo" log -1 --format='%h %s' "$commit")"
    compose=$(mktemp -d "${TMPDIR:-/tmp}/uso-dead-compose.XXXXXX") && bash "$here/dead-compose.sh" "$compose" || end 2 "NOT RUN: no docker compose for the stack"
    locks_take old new
    look 'old new' || end 2 "NOT RUN: a server is not free"
    send_compose "$OLD" "$TOOLS" && send_compose "$NEW" "$ROOMDIR" || end 2 "NOT RUN: docker compose did not reach a server, or does not run there"
    old_side "$shape"

    say "== the new server"
    on "$NEW" "bash $ROOMDIR/dead-new.sh images $ROOMDIR/kopia.tar && bash $ROOMDIR/dead-new.sh images-set $ROOMDIR/set" && send_tree "$NEW" "$ROOMDIR" "$commit" || end 2 "NOT RUN: $NEW was not prepared"
    open_room=1
    on "$NEW" "php $ROOMDIR/dead-room.php enter --ip $NEW_IP --wall $OLD_IP --port 9010"; rc=$?
    ((rc == 2)) && open_room=''
    ((rc == 0)) || end 2 "NOT RUN: the room was not entered ($rc)"
    on "$NEW" "bash $ROOMDIR/dead-new.sh bare $ROOMDIR/kopia.tar"; rc=$?
    ((rc == 0)) && { printf '%s\n%s\n%s\n' "$rpw" "$key" "$sec" | on "$NEW" "bash $ROOMDIR/dead-new.sh place $OLD_IP"; rc=$?; }
    ((rc == 0)) && { on "$NEW" "bash $ROOMDIR/dead-new.sh office"; rc=$?; }
    # from here on nothing can be red by itself: what is missing afterwards is missing in the facts, and the comparison says so
    r=0
    ((rc == 0)) && { printf '%s\n%s\n%s\n' "$rpw" "$key" "$sec" | on "$NEW" "bash $ROOMDIR/dead-new.sh data"; r=$?; ((r == 0)) && { on "$NEW" "bash $ROOMDIR/dead-new.sh apps $ROOMDIR/set"; r=$?; }; on "$NEW" "bash $ROOMDIR/dead-new.sh vm" || r=$?; on "$NEW" "bash $ROOMDIR/dead-new.sh down"; }
    ((r == 0)) || say "bringing the set back ended with $r: the report says what is missing"
    on "$NEW" "cd $ROOMDIR && tar -cf - out" | tar -C "$run/offer" --strip-components 1 -xf - 2>/dev/null
    on "$NEW" "cd $JROOM && tar -cf - before-live.json before-quiet.json \$(ls s0*.json)" > "$run/room-journal.tar"
    leave_room || say "$NEW IS NOT BACK AS BEFORE: the verdict comes first, then it is tried once more"         # open_room stays set: finish() leaves again and ends with 3
    disturbed "$run"
    ((rc == 1)) && end 1 "RED: the guide did not lead to an office that can be asked - $run"
    ((rc == 0)) || end 2 "NOT RUN to its end ($rc): $run"

    say "== claim against offer"
    git -C "$repo" show "$commit:public/desks/backup/lang/en.json" | node -e 'const t = JSON.parse(require("fs").readFileSync(0, "utf8")); console.log(JSON.stringify({ found_new: t["pk.found_new"], no_settings: t["notice.no_settings"] }))' > "$run/offer/backup-texts.json"
    for r in move apps vms backup; do
        node "$here/page.mjs" --states "$run/offer/states" "$([[ $r == backup ]] || echo restore/)$r" --lang en --tree "$commit" --json > "$run/offer/page-$r.json" 2> "$run/offer/page-$r.err" || say "page $r: $(tail -1 "$run/offer/page-$r.err")"
    done
    blot "$run"
    check "$run" $(((SECONDS - from) / 60)); rc=$?
    word=$(grep -E '^(GREEN|RED|NO VERDICT)' "$run/report.txt" | tail -1)
    say "kept in $run"
    exit $rc
}
# ------------------------------------------------------------------------------------------ a room for a person
owner='' secret='' tunnel='' chrome='' profile=''
WEB=18990 CDP=19333
owner_off() {       # the browser, the tunnel and the access data go first, whatever happened
    [[ -n $chrome ]] && kill "$chrome" 2>/dev/null
    [[ -n $tunnel ]] && kill "$tunnel" 2>/dev/null
    [[ -n $secret && $secret == */uso-dead-access.* ]] && rm -rf "$secret"
    [[ -n $profile && $profile == */uso-dead-chrome-* ]] && { sleep 1; rm -rf "$profile"; }
    [[ -n $owner && -d $owner ]] && : > "$owner/closed"
    chrome='' tunnel='' secret='' profile=''
}
hold() {
    local commit run rc rpw key sec dpw from=$SECONDS until=${2:-} left i n=0
    commit=$(git -C "$repo" rev-parse --verify -q "$1^{commit}") || end 2 "NOT RUN: no commit $1 here"
    command -v node >/dev/null && command -v openssl >/dev/null || end 2 "NOT RUN: node or openssl is missing"
    until=${until:-02:15}
    [[ $until =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] || end 2 "NOT RUN: until when? HH:MM"
    left=$(minutes_to "$until"); ((left >= 30 && left <= 300)) || end 2 "NOT RUN: $until is $left minutes away: between 30 minutes and 5 hours make sense"
    for i in $WEB $CDP; do (exec 3<>"/dev/tcp/127.0.0.1/$i") 2>/dev/null && end 2 "NOT RUN: port $i on this Mac is taken"; done
    run=$RUNS/$(date +%Y%m%d-%H%M)-hold-${commit:0:8}
    mkdir -p "$run/claim" "$run/offer" || end 2 "NOT RUN: no folder $run"
    exec > >(tee "$run/log.txt") 2>&1
    say "server dead, a room for a person until $until: $1 = $(git -C "$repo" log -1 --format='%h %s' "$commit")"
    caffeinate -i -w $$ 2>/dev/null &
    locks_take old new
    look 'old new' || end 2 "NOT RUN: a server is not free"
    old_side

    say "== the new server"
    on "$NEW" "bash $ROOMDIR/dead-new.sh images $ROOMDIR/image-kopia.tar && bash $ROOMDIR/dead-new.sh images $ROOMDIR/image-mariadb.tar mariadb:11 && mv $ROOMDIR/dead-web.php $ROOMDIR/web.php" \
        && send_tree "$NEW" "$ROOMDIR" "$commit" || end 2 "NOT RUN: $NEW was not prepared"
    open_room=1
    on "$NEW" "php $ROOMDIR/dead-room.php enter --ip $NEW_IP --wall $OLD_IP --port 9010 --until $until"; rc=$?
    ((rc == 2)) && open_room=''
    ((rc == 0)) || end 2 "NOT RUN: the room was not entered ($rc)"
    on "$NEW" "pgrep -f '^php $JROOM/dead-room.php watch' >/dev/null" || end 2 "NOT RUN: the server does not watch the time itself"
    on "$NEW" "cd / && PHP_CLI_SERVER_WORKERS=6 setsid -f php -S 127.0.0.1:$WEB $ROOMDIR/web.php < /dev/null > /var/log/uso-dead-web.log 2>&1"
    ssh -o BatchMode=yes -o ControlPath=none -o ExitOnForwardFailure=yes -o ServerAliveInterval=15 -N -L "127.0.0.1:$WEB:127.0.0.1:$WEB" "$NEW" < /dev/null > /dev/null 2>&1 & tunnel=$!; disown "$tunnel"
    for ((i = 0; i < 40; i++)); do curl -s -o /dev/null -m 3 "http://127.0.0.1:$WEB/" && break; sleep 0.5; done
    ((i < 40)) || end 2 "NOT RUN: the pages of $NEW do not come through"

    owner=$(mktemp -d /tmp/uso-owner.XXXXXX) && secret=$(mktemp -d "${TMPDIR:-/tmp}/uso-dead-access.XXXXXX") || end 2 "NOT RUN: no folder for the person"
    read -r chrome profile < <(node "$here/dead-browser.mjs" --port $CDP --pictures "$owner/pictures" start "http://127.0.0.1:$WEB/SecretaryOffice")
    [[ -n $chrome ]] || end 2 "NOT RUN: no browser for the person"
    owner_folder
    say "READY after $(((SECONDS - from) / 60)) min $(((SECONDS - from) % 60)) s, open until $until"
    say "for the person:      $owner/SHEET.txt"
    say "not for the person:  $run/expected.txt (the database's content)"

    # the Mac leaves three minutes before the server would do it itself
    left=$(minutes_to "$until"); ((left <= 300)) || left=3
    i=$((SECONDS + (left - 3) * 60))
    while [[ ! -e $owner/done ]] && ((SECONDS < i)); do
        sleep 10
        ((n = (n + 1) % 6)) || { on "$NEW" "test -d $JROOM"; [[ $? == 1 ]] && { say "the server has put itself back"; break; }; }
    done
    [[ -e $owner/done ]] && say "the person is done" || say "the time is over"
    : > "$owner/closed"
    on "$NEW" "D=\$(sed -n 's/^DATA_DIR=\"\{0,1\}\([^\"]*\)\"\{0,1\}\$/\1/p' /boot/config/plugins/unraid-secretary-office/unraid-secretary-office.cfg 2>/dev/null | tail -1); mkdir -p $ROOMDIR/out/states
        { docker ps -a --format '{{.Names}} {{.Image}} {{.Status}}'; ls /etc/libvirt/qemu/*.xml; zfs list -H -o name; ls -R /boot/config/shares /boot/config/plugins/dockerMan/templates-user; } > $ROOMDIR/out/end.txt 2>&1
        [ -n \"\$D\" ] && cp \"\$D\"/*.json $ROOMDIR/out/states/ 2>/dev/null; [ -n \"\$D\" ] && cp -r \"\$D\"/restore $ROOMDIR/out/restore 2>/dev/null; cd $ROOMDIR && tar -cf - out" 2>/dev/null | tar -C "$run/offer" --strip-components 1 -xf - 2>/dev/null
    [[ -n $owner ]] && cp -R "$owner" "$run/owner"
    leave_room || say "$NEW IS NOT BACK AS BEFORE: it is tried once more"
    disturbed "$run"
    blot "$run" "$owner"
    say "kept in $run"
    [[ -z $open_room ]] && end 0 "the room was held and left, everything is as before; what the person says decides"
    exit 3
}
# a password seen in the terminal does not stay in what is kept. Uses the secrets of its caller
blot() {
    local s f
    for s in "$rpw" "$sec" "$dpw" "$key"; do
        [[ ${#s} -ge 16 ]] || continue
        while IFS= read -r f; do say "a secret of this run was in $f: blotted out"; S=$s perl -pi -e 's/\Q$ENV{S}\E/(secret)/g' "$f"; done < <(printf '%s\n' "$s" | grep -rlFf /dev/stdin "$@" 2>/dev/null)
    done
}
minutes_to() { local h=${1%:*} m=${1#*:}; echo $(((10#$h * 60 + 10#$m - 10#$(date +%H) * 60 - 10#$(date +%M) + 1440) % 1440)); }
# what the person gets: the sheet, the guide, one command, and the access data in a place of their own
owner_folder() {
    local r v
    mkdir -p "$owner/guide" "$owner/pictures"
    (umask 077; printf 'Offsite backup of the family server (Kopia, S3 storage)\n\nendpoint: %s:9010 (no TLS)\nbucket: uso-dead\nprefix: repo/\naccess key: %s\nsecret key: %s\nrepository password: %s\n' "$OLD_IP" "$key" "$sec" "$rpw" > "$secret/passwords.txt")
    printf '%s\n%s\n%s\n%s\n%s\n%s\n' "$OLD_IP:9010" uso-dead repo/ "$key" "$sec" "$rpw" | (umask 077; cat > "$secret/connect")
    git -C "$repo" show "$commit:docs/GUIDE.md" > "$owner/guide/GUIDE.md"
    mkdir -p "$run/old-states" && cp "$run/claim/restore.json" "$run/old-states/restore.json"
    for r in move apps vms; do node "$here/page.mjs" --states "$run/old-states" "restore/$r" --lang en --open --host Tower --tree "$commit" > "$owner/guide/old-server-page-$r.txt" 2>/dev/null || say "note: no printout of the old page $r"; done
    v=$(node -e 'const c = require("crypto"); let s = ""; for (let i = 1; i <= 1000; i++) s += c.createHash("sha256").update(String(i)).digest("hex"); console.log(c.createHash("md5").update(s).digest("hex"))')
    cat > "$run/expected.txt" << EOF
Not for the person in the room before they are done.
App uso-dead-db, database «dead», table t: 1000 rows; md5 over all values v in the order of id: $v
Asked in the room with:
  echo "set session group_concat_max_len = 10000000; select count(*), md5(group_concat(v order by id separator '')) from dead.t" | docker exec -i uso-dead-db sh -c 'MYSQL_PWD=\$MARIADB_ROOT_PASSWORD mariadb -uroot -N'
VM uso-vm-plain: it is back when its name is under «do vms». Its disk has no system on it and is not part of this.
EOF
    sed -e "s|@FOLDER@|$owner|g; s|@ACCESS@|$secret/passwords.txt|g; s|@UNTIL@|$until|g" "$here/dead-owner.txt" > "$owner/SHEET.txt"
    printf '#!/bin/bash\nexec bash %q %q %q %q "$@"\n' "$here/dead-owner.sh" "$owner" "$secret/connect" "$NEW $WEB $CDP $until" > "$owner/do"; chmod 755 "$owner/do"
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
    all) all "${2:?a commit}" "${3:-}" ;;
    room) room "${2:-}" ;;
    hold) hold "${2:?a commit}" "${3:-}" ;;
    vm-disk)
        locks_take old
        send "$OLD" "$TOOLS" dead-old.sh dead-probe.sh dead-vm.sh && on "$OLD" "bash $TOOLS/dead-old.sh check $OLD_IP" || end 2 "NOT RUN: $OLD is not free"
        on "$OLD" "bash $TOOLS/dead-vm.sh fetch && bash $TOOLS/dead-vm.sh build"; rc=$?
        on "$OLD" "bash $TOOLS/dead-vm.sh undo" || end 3 "a VM uso-dead-… is left on $OLD"
        exit $rc ;;
    look) locks_take old new; look 'old new'; exit $? ;;
    status)
        say "$NEW:"; on "$NEW" "if [ -f $JROOM/dead-room.php ]; then php $JROOM/dead-room.php status; else echo 'nothing is parked'; fi"
        say "$OLD:"; on "$OLD" "if [ -d /boot/config/plugins/uso-dead-old ]; then ls -l /boot/config/plugins/uso-dead-old; else echo 'nothing is open'; fi" ;;
    leave)
        locks_take old new
        open_room=1
        room_tools && LEAVE=$ROOMDIR/dead-room.php
        send "$OLD" "$TOOLS" dead-old.sh dead-probe.sh dead-vm.sh || end 3 "$OLD is not reachable"
        open_old=1 open_target=1; exit 0 ;;
    check) check "${2:?run folder}" ;;
    runs) echo "$RUNS" ;;
    selftest) php "$here/dead-selftest.php" "${@:2}" ;;
    *) awk 'NR > 1 { if (!/^#/) exit; sub(/^# ?/, ""); print }' "$0"; exit 2 ;;
esac
