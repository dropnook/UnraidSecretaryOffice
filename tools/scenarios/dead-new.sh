#!/bin/bash
# The new server of the release test «server dead» (README.md, «Server dead»): inside the fresh room (dead-room.php) the
# guide «Onto a new server» is followed by hand until the office can be asked what it can bring back. Runs on the test
# server that plays the new one, as root; sent there by dead.sh into /tmp/uso-dead-new with the tree under test.
#
# The way the copies left the old server is $USO_DEAD_LEG: s3 (when not set), usb-kopia or usb-files. The order for each:
#   s3         bare, place, office, data, apps, vm
#   usb-…      bare, (the disk arrives), office, disk, data, apps, vm, disk-off
#
#   dead-new.sh images <file> [<image>]    before the room: an image (Kopia's) out of this server's Docker (no pull later)
#   dead-new.sh images-set <folder>        … and those of the set, packed
#   dead-new.sh bare <image file>          the shares, Docker, the proof that nothing is here
#   dead-new.sh place <address>            three secrets on stdin (repository password, S3 key, S3 secret): Kopia, the place
#   dead-new.sh office                     the office from the tree under test, Mr. Restori hired and asked
#   dead-new.sh disk <address>             the repository password on stdin (an encrypted disk): the USB disk looked for and connected on
#                                          Mr. Restori's page, the backup place fetched from it
#   dead-new.sh data                       the same secrets on stdin: every name in the repository listed, the set's data fetched - in
#                                          Kopia itself with the commands of the app's row, or from the disk with «Restore…» -, the secrets
#                                          looked for in what came back
#   dead-new.sh apps <folder of images>    each app back through «Restore…» («Set up here…») and Unraid's Docker page, then looked at:
#                                          running? its data? Then once more from an empty database and the dump alone
#   dead-new.sh vm                         the VM that boots, when it was copied: «Restore…» without the VM service, the service on, its disk
#                                          fetched, «Restore…», started, asked
#   dead-new.sh disk-off                   the disk disconnected on Mr. Restori's page
#   dead-new.sh down                       the set's containers and network away
#
# data and apps only write down what they saw ($OUT/facts.tsv: unit, what, value; $OUT/repo-files.tsv): dead-compare.mjs on the
# Mac knows what it should be. The test's expected values are never on this server.
#
# Every step a person does outside the office is counted by hand(): what, and the key of our text that says so (dead-compare.mjs looks
# whether it stands on a page). A step no text mentions is marked «-». Everything this makes at the top of a disk or on the flash is noted with the room first.
# Exit: 0 done, 1 red (the product, or the proof of freshness), 2 the test could not go on.
set -u
PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin
. "$(dirname "${BASH_SOURCE[0]}")/dead-probe.sh"
readonly HERE=/tmp/uso-dead-new
readonly OUT=$HERE/out
readonly TREE=$HERE/tree
readonly ROOM=/boot/config/plugins/uso-dead/dead-room.php
readonly PL=unraid-secretary-office
readonly FLASH=/boot/config/plugins/$PL
readonly KIMG=ghcr.io/imagegenius/kopia:latest
readonly SHARE=UnraidSecretaryOffice
readonly LEG=${USO_DEAD_LEG:-s3}
[[ $LEG == s3 || $LEG == usb-kopia || $LEG == usb-files ]] || { echo "no leg $LEG"; exit 2; }

say() { printf '%s %s\n' "$(date +%T)" "$*"; }
hand() { printf '%s\t%s\n' "$1" "$2" >> "$OUT/hand.tsv"; say "by hand: $2"; }       # <text of ours, or -> <what>
until_ok() { local n=$1; shift; while ((n-- > 0)); do "$@" >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }
made() { php "$ROOM" made "$1" "$2"; }
in_room() { [[ -f /boot/config/plugins/uso-dead/entered.mark && ! -f /boot/config/plugins/uso-dead/home.mark ]] || { say "the room is not open"; exit 2; }; }

images() { local i=${2:-$KIMG}; docker image inspect "$i" >/dev/null 2>&1 || { say "no image $i here"; return 2; }; docker save -o "${1:?}" "$i" && ls -l "$1" | awk '{ print "image saved: " int($5 / 1048576) " MB" }'; }

images_set() {
    local i n=0
    mkdir -p "${1:?}" && docker tag "$PSRC" "$PIMG" || return 2
    for i in "$AIMG" "$DIMG" "$PIMG"; do n=$((n + 1)); (set -o pipefail; docker save "$i" | zstd -q -1 -T0 -o "$1/$n.tar.zst") || { docker image rm "$PIMG" >/dev/null; say "the image $i was not saved"; return 2; }; done
    docker image rm "$PIMG" >/dev/null                  # only the second name: the server is as before when the room looks at it
    du -sm "$1" | awk '{ print "images of the set saved: " $1 " MB" }'
}

share() {           # <name> [<text>]: Unraid's own «Add Share», as its page sends it; on this server's pool
    local n=$1
    made ds "cache/$n" || return 2
    ( SC_DIR=$HERE; KEEP_STASH=$HERE/stash; . "$HERE/states-common.sh"; . "$HERE/states-shares.sh"; share_make "$n" only cache ) || return 2
    hand "${2:-move.s2_text}" "Shares → Add Share: $n"
}
# what Mr. Restori finds on this server, by his own code, without an office installed
scan() {
    mkdir -p "$HERE/scan/data" "$HERE/scan/run"
    OFFICE_DATA_DIR=$HERE/scan/data OFFICE_RUN_DIR=$HERE/scan/run OFFICE_TMP_DIR=$HERE/scan/run php -d date.timezone="$(sed -n 's/^timeZone="\(.*\)"/\1/p' /var/local/emhttp/var.ini)" -d display_errors=stderr -r '
        define("AGENT_LIBRARY_ONLY", 1); define("OFFICE_WEB", $argv[1] . "/public"); require $argv[1] . "/agent/agent.php";
        echo json_encode(rsScan(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);' "$TREE"
}
bare() {
    in_room; mkdir -p "$OUT"; : > "$OUT/hand.tsv"
    share appdata && share system && share "$SHARE" && share domains || return 2
    say "Docker on, with nothing in it"
    local cfg=/boot/config/docker.cfg
    sed 's/^DOCKER_ENABLED="[^"]*"/DOCKER_ENABLED="yes"/' "$cfg" > "$cfg.uso-dead-tmp" && mv "$cfg.uso-dead-tmp" "$cfg" && emcmd cmdStatus=Apply || return 2
    until_ok 180 docker info || { say "Docker does not start"; return 2; }
    [[ -z $(docker ps -aq) && -z $(docker images -q) ]] || { say "Docker is not empty: the room is not fresh"; return 1; }
    hand move.s2_docker "Settings → Docker → Enable Docker: Yes"
    say "the proof that nothing is here"
    scan > "$OUT/fresh.json" 2> "$OUT/fresh.err" || { say "the look failed: $(head -c 300 "$OUT/fresh.err")"; return 2; }
    zfs list -H -o name > "$OUT/fresh-datasets.txt"
    jq -e '(.place.found | not) and ((.apps // []) | length) == 0 and ((.vms // []) | length) == 0 and ([.shares_back[]? | select((.snaps // 0) > 0 or .kopia != null)] | length) == 0' "$OUT/fresh.json" >/dev/null \
        || { say "NOT FRESH: $(jq -c '{place: .place, apps: [.apps[]?.name], vms: [.vms[]?.name], back: [.shares_back[]?.name]}' "$OUT/fresh.json" | cut -c1-500)"; return 1; }
    grep -q 'uso-dead-park\|\.uso-dead' "$OUT/fresh.json" && { say "NOT FRESH: the office looks into the park"; return 1; }
    [[ $LEG == usb-files ]] || docker load -i "${1:?}" >/dev/null || return 2       # plain files need no Kopia: there is none here, not even its image
    say "fresh: no place, no app, no VM, no earlier version"
}
# kopia_make [<docker's -v …>…]: Kopia as the guide installs it. Called again, it is the same one after «Edit → Apply»: with other paths
kopia_make() {
    docker rm -f kopia >/dev/null 2>&1
    mkdir -p /mnt/user/appdata/kopia/cache || return 2
    docker run -d --name kopia --hostname kopia --network bridge --label net.unraid.docker.icon=/plugins/dynamix.docker.manager/images/question.png \
        -e PUID=0 -e PGID=0 -e UMASK=022 -e KOPIA_PERSIST_CREDENTIALS_ON_CONNECT=true --env-file <(printf 'USERNAME=uso-dead\nPASSWORD=%s\n' "$(openssl rand -hex 16)") \
        -v /mnt/user/appdata/kopia:/config -v /mnt/user/appdata/kopia/cache:/cache "$@" "$KIMG" >/dev/null || return 2
    until_ok 60 docker exec kopia kopia --version || return 2
}
wall() {            # <address> [<port that stays open>]: nothing of the old server but that
    timeout 8 bash -c "exec 3<>/dev/tcp/$1/22" 2>/dev/null && { say "the old server can still be reached on port 22: the wall is not up"; return 2; }
    [[ -z ${2:-} ]] || timeout 8 bash -c "exec 3<>/dev/tcp/$1/$2" 2>/dev/null || { say "the backup target does not answer"; return 2; }
}
# holes_ok <share>: may Kopia leave a VM disk's empty parts out? As the page decides (desk.js keepsHoles): only where all the share's
# folders lie on XFS or Btrfs. On ZFS Kopia 0.23.1 panics with --write-sparse-files and leaves an empty disk behind
holes_ok() {
    local d n=0
    for d in /mnt/*/"$1"; do
        [[ $d == /mnt/user/* || $d == /mnt/user0/* || ! -d $d ]] && continue
        case $(stat -f -c %T "$d") in xfs|btrfs) n=$((n + 1)) ;; *) return 1 ;; esac
    done
    ((n > 0))
}
# kopia_to <snapshot> <path in it> <share/folder> [sparse]: the printed command of the guide and of an app's row, its flags included
kopia_to() {
    timeout 900 docker exec kopia kopia --no-progress restore --mode=local --no-overwrite-directories --no-overwrite-files --no-overwrite-symlinks ${4:+--write-sparse-files} \
        "$1/$2" "/restore/$3" > "$HERE/restore.out" 2>&1 < /dev/null || { tail -1 "$HERE/restore.out" | cut -c1-200; return 1; }
    [[ -e /mnt/user/$3 ]] || { echo "Kopia has finished, but nothing is there"; return 1; }
    echo back
}
place_list() { (cd "$1" && find . -maxdepth 3 -printf '%P\n' | sort) > "$OUT/place.txt"; }
place() {
    local ip=$1 rpw key sec id n r; local -a see=()
    in_room; IFS= read -r rpw; IFS= read -r key; IFS= read -r sec
    for n in "$SHARE" appdata domains; do see+=(-v "/mnt/user/$n:/restore/$n"); done
    kopia_make "${see[@]}" || return 2
    hand kback.a "Kopia installed"
    hand kback.b "a path for each share: /restore/$SHARE, /restore/appdata, /restore/domains"
    wall "$ip" 9010 || return 2
    printf '%s\n%s\n%s\n' "$rpw" "$key" "$sec" | timeout 180 docker exec -i kopia sh -c 'IFS= read -r KOPIA_PASSWORD; IFS= read -r AWS_ACCESS_KEY_ID; IFS= read -r AWS_SECRET_ACCESS_KEY
        export KOPIA_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; exec kopia --no-progress "$@"' sh repository connect s3 --bucket=uso-dead --prefix=repo/ --endpoint="$ip:9010" --disable-tls \
        --override-username=root --override-hostname=kopia > "$HERE/connect.out" 2>&1 || { say "Kopia does not connect: $(tail -2 "$HERE/connect.out" | tr '\n' ' ')"; return 2; }
    hand kback.c "Kopia connected to the same repository, its password and keys typed in"
    docker exec kopia kopia --no-progress snapshot list --all --json > "$HERE/list.json" 2>/dev/null || return 2
    jq '[.[] | {source: "\(.source.userName)@\(.source.host):\(.source.path)", id: .id, time: .startTime}]' "$HERE/list.json" > "$OUT/sources.json"
    id=$(newest "/uso/$SHARE")
    [[ -n $id ]] || { say "the repository holds no copy of the share $SHARE"; return 1; }
    hand kback.d "the source of the share $SHARE found in the list"
    r=$(kopia_to "$id" backup "$SHARE/backup") || { say "the backup place did not come back: $r"; return 1; }
    hand kback.e "the backup place fetched with the printed command"
    place_list "/mnt/user/$SHARE/backup"
}
data_dir() { sed -n 's/^DATA_DIR="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "$FLASH/$PL.cfg" | tail -1; }
# look_again [<n>]: Mr. Restori's «Look again now», and what his pages are drawn from: out/states, or out/states-<n> for a moment on the way
look_again() {
    local i d=$OUT/states${1:+-$1}
    for i in 1 2 3; do php "$HERE/ask.php" --wait 180 restore.refresh > "$HERE/refresh.out" && break; sleep 5; done
    jq -e .ok "$HERE/refresh.out" >/dev/null || { say "Mr. Restori does not look: $(head -c 300 "$HERE/refresh.out")"; return 2; }
    mkdir -p "$d" && cp "$D"/*.json "$d/" && cp "$D/restore.json" "$OUT/restore.json" || return 2
}
office() {
    local v ver D
    in_room
    v=$(sed -n "s/^const OFFICE_VERSION = '\([^']*\)'.*/\1/p" "$TREE/src/bootstrap.php"); ver=$(date -u +%Y.%m.%d)z
    (cd "$TREE" && bash plugin/build.sh "$v" "$ver") > "$HERE/build.out" 2>&1 || { say "the plugin was not built: $(tail -2 "$HERE/build.out" | tr '\n' ' ')"; return 2; }
    made flash "$PL" && made flash "$PL.plg" || return 2
    mkdir -p "$FLASH" && cp "$TREE/dist/$PL-$ver.txz" "$FLASH/" || return 2
    plugin install "$TREE/dist/$PL.plg" forced > "$HERE/install.out" 2>&1 < /dev/null
    [[ -f /var/log/plugins/$PL.plg ]] || { say "the office did not install: $(tail -3 "$HERE/install.out" | tr '\n' ' ')"; return 2; }
    if [[ $LEG == s3 ]]; then hand move.s4_text "the office installed"; else hand move.s3_target_ask "the office installed, the disk plugged in"; fi
    until_ok 120 php "$HERE/ask.php" office.ping || { say "the agent does not answer"; return 2; }
    php "$HERE/ask.php" office.hire '{"desks":["restore"]}' > "$HERE/hire.out" || { say "Mr. Restori was not hired: $(head -c 300 "$HERE/hire.out")"; return 2; }
    D=$(data_dir); look_again || return 2
    printf 'office %s, engine %s, Unraid %s\n' "$v" "$(sed -n 's/^UB_VERSION="\([^"]*\)".*/\1/p' "$TREE/backup/lib/common.sh")" "$(sed -n 's/^version="\(.*\)"/\1/p' /etc/unraid-version)" > "$OUT/versions.txt"
    say "the office's look: $(jq -c '{place: .place.found, apps: [.apps[].name], vms: [.vms[].name]}' "$OUT/restore.json" | cut -c1-400)"
}

# ------------------------------------------------------------------------------------------- the set comes back and runs
fact() { printf '%s\t%s\t%s\n' "$1" "$2" "$(tr '\t\n' '  ' <<< "$3" | sed 's/ *$//')" >> "$OUT/facts.tsv"; }      # <unit> <what> <value>
newest() { jq -r --arg p "$1" '[.[] | select(.source.path == $p and (.incomplete // "") == "")] | sort_by(.startTime) | last | .id // empty' "$HERE/list.json"; }
asked() { php "$HERE/ask.php" --wait 180 "$@" > "$HERE/ask.out"; jq -e .ok "$HERE/ask.out" >/dev/null 2>&1 || { say "$1: $(jq -r '.error.key // "no answer"' "$HERE/ask.out" 2>/dev/null)"; return 1; }; }
usb_key() { cat "$HERE/usb.key"; }
# how the office holds the disk right now, kept as a fact: ro, or whatever else it is. Looked at whenever something is done with the disk
disk_seen() {
    local h
    [[ $LEG != s3 ]] || return 0
    while IFS= read -r h; do grep -qxF "disk"$'\t'"mounted"$'\t'"$h" "$OUT/facts.tsv" || fact disk mounted "$h"; done < <(awk -v a="/mnt/addons/$SHARE/targets/" 'index($2, a) == 1 { split($4, o, ","); print o[1] }' /proc/mounts)
}
done_is() { case $1 in ok|warnings) echo back ;; *) echo "$1" ;; esac; }
# what Mr. Restori's list of the disk says: its sources (a repository), or its units with their states (plain files)
origin_of() { jq -r --arg p ":/uso/$1" '[.[] | select(.source | endswith($p))][0].source // empty' "$OUT/sources.json"; }
state_of() { jq -r --arg d "$1" '[.[] | select(.dir == $d)][0].states[0].state // empty' "$OUT/disk-units.json"; }
# from_repository <origin> <path in the source, or nothing> : «Restore…» of an entry of «Show what it holds», its newest snapshot
from_repository() {
    local id
    asked restore.kopia_list "$(jq -cn --arg t "$(usb_key)" --arg o "$1" '{target: $t, origin: $o}')" >&2 || { echo "refused $(jq -r '.error.key // "no answer"' "$HERE/ask.out")"; return; }
    id=$(jq -r '[.snapshots[] | select((.incomplete // "") == "")] | sort_by(.time) | last | .id // empty' "$HERE/ask.out"); [[ -n $id ]] || { echo 'no whole snapshot'; return; }
    bring "$(jq -cn --arg t "$(usb_key)" --arg o "$1" --arg i "$id" --arg p "$2" '{kind: "kopia", target: $t, origin: $o, snapshot: $i, path: $p} + if $p == "" then {} else {mode: "swap"} end')"
}
# the steps on the page «Onto a new server» for a disk: looked for, connected, the backup place fetched
disk() {            # <address>
    local rpw='' uuid ref in=/var/run/$PL/inbox r o base
    in_room; [[ $LEG != usb-kopia ]] || IFS= read -r rpw
    D=$(data_dir); [[ -d $D ]] || { say "no office"; return 2; }
    : > "$OUT/facts.tsv"; : > "$OUT/repo-files.tsv"
    wall "$1" || return 2
    docker ps -a --format '{{.Names}}' | grep -q . && { say "a container is here already: nothing would be proved"; return 2; }
    [[ $LEG != usb-kopia ]] || { kopia_make || return 2; hand move.s3_target_ask "Kopia installed"; }
    asked restore.targets_look || return 1
    hand tg.look "Mr. Restori → USB disks → Look for backup disks"
    look_again 1 || return 2
    uuid=$(jq -r --arg m "${LEG#usb-}" '[.targets.found[]? | select(.mode == $m)] | if length == 1 then .[0].fs_uuid else empty end' "$OUT/restore.json")
    [[ -n $uuid ]] || { say "the office does not find the disk: $(jq -c '[.targets.found[]? | {mode, label, whose}]' "$OUT/restore.json")"; return 1; }
    if [[ $LEG == usb-kopia ]]; then
        # two paths are missing in this Kopia, and his page says so one after the other
        mkdir -p "/mnt/addons/$SHARE/targets" "/mnt/user/$SHARE/restore/kopia" || return 2
        kopia_make -v "/mnt/addons/$SHARE/targets:/uso-targets:rw,slave" || return 2
        hand tg.mapping "Docker → kopia → Edit: the path /uso-targets, Read/Write - Slave"
        look_again 2 || return 2
        kopia_make -v "/mnt/addons/$SHARE/targets:/uso-targets:rw,slave" -v "/mnt/user/$SHARE/restore/kopia:/uso-restore" || return 2
        hand kr.none "Docker → kopia → Edit: a writable folder for restores"
        look_again || return 2
        ref=$(openssl rand -hex 16); [[ $ref =~ ^[0-9a-f]{32}$ ]] || return 2        # as the page hands a password over: through RAM, taken once
        mkdir -p "$in" && chmod 700 "$in" && (umask 077; printf '%s' "$rpw" | jq -Rs '{password: .}' > "$in/$ref.secret") || return 2
        asked restore.target_connect "$(jq -cn --arg d "$uuid" --arg r "$ref" '{disk: $d, secret_ref: $r}')" || return 1
        hand tg.connect "Connect for restore…, the password from the sheet typed in"
    else
        asked restore.files_connect "$(jq -cn --arg d "$uuid" '{disk: $d}')" || return 1
        hand tg.connect "Connect for restore…"
    fi
    jq -r .target "$HERE/ask.out" > "$HERE/usb.key"; [[ $(usb_key) =~ ^ro-[0-9a-f]{8}$ ]] || { say "the disk is connected, but not to read only: $(usb_key)"; return 1; }
    disk_seen; look_again 3 || return 2
    if [[ $LEG == usb-kopia ]]; then
        asked restore.target_sources "$(jq -cn --arg t "$(usb_key)" '{target: $t}')" || return 1
        jq '[.sources[] | {source: .origin, kind}]' "$HERE/ask.out" > "$OUT/sources.json"
        o=$(jq -r '[.[] | select(.kind == "place")][0].source // empty' "$OUT/sources.json"); [[ -n $o ]] || { say "the office finds no backup place on the disk"; return 1; }
        r=$(from_repository "$o" ''); hand move.s3_target "the backup place fetched"
    else
        asked restore.target_states "$(jq -cn --arg t "$(usb_key)" '{target: $t}')" || return 1
        jq '[.list.units[] | {dir, kind, name, place, states: [.states[] | {state}]}]' "$HERE/ask.out" > "$OUT/disk-units.json"
        r=$(bring "$(jq -cn --arg t "$(usb_key)" '{kind: "usb_place", usb: $t}')"); hand move.s3_files "the backup place fetched"
    fi
    [[ $r == ok || $r == warnings ]] || { say "the backup place did not come back: $r"; return 1; }
    look_again || return 2
    base=$(jq -r 'select(.place.found) | .place.base // empty' "$OUT/restore.json"); [[ -d $base ]] || { say "the place was fetched, but the office does not see it"; : > "$OUT/place.txt"; return 0; }
    place_list "$base"
    say "the office's look: $(jq -c '{place: .place.found, apps: [.apps[].name], vms: [.vms[].name]}' "$OUT/restore.json" | cut -c1-400)"
}
disk_off() {
    disk_seen
    asked restore.target_disconnect "$(jq -cn --arg t "$(usb_key)" '{target: $t}')"
}
data_s3() {
    local src id a r
    : > "$OUT/facts.tsv"; : > "$OUT/repo-files.tsv"
    say "every name in the repository"
    while IFS=$'\t' read -r src id; do
        timeout 300 docker exec kopia kopia --no-progress ls -r "$id" < /dev/null 2> "$HERE/ls.err" | sed 's|/$||' | awk -v s="$src" '{ print s "\t" $0 }' >> "$OUT/repo-files.tsv"
        ((PIPESTATUS[0] == 0)) || { say "Kopia does not list $src: $(tail -1 "$HERE/ls.err")"; return 2; }
    done < <(jq -r '.[] | [.source.path, .id] | @tsv' "$HERE/list.json")
    say "$(wc -l < "$OUT/repo-files.tsv") names in $(jq length "$HERE/list.json") snapshots"
    for a in "$WEB" "$DB" "$NODUMP"; do
        id=$(newest "/uso/.apps/$a"); [[ -n $id ]] || { fact "app:$a" data 'no source of its own in the repository'; continue; }
        r=$(kopia_to "$id" "appdata/$a" "appdata/$a"); fact "app:$a" data "$r"; hand ob.where "the data of $a fetched with the command in its row"
    done
    id=$(newest /uso/appdata)
    for a in "$PG" "$STACK"; do
        [[ -n $id ]] || { fact "app:$a" data 'the share appdata is not in the repository'; continue; }
        # of the stack only the data: its compose file and .env are the office's to bring back
        [[ $a == "$STACK" ]] && { mkdir -p "/mnt/user/appdata/$a" || return 2; a=$a/data; }
        r=$(kopia_to "$id" "$a" "appdata/$a"); fact "app:${a%/data}" data "$r"; hand ob.where "the data of ${a%/data} fetched with the command in its row"
    done
}
data_disk() {
    local a o r st
    if [[ $LEG == usb-kopia ]]; then
        for a in "$WEB" "$DB" "$NODUMP"; do
            o=$(origin_of ".apps/$a"); [[ -n $o ]] || { fact "app:$a" data 'no source of its own on the disk'; continue; }
            fact "app:$a" data "$(done_is "$(from_repository "$o" "appdata/$a")")"
        done
        o=$(origin_of appdata)
        for a in "$PG" "$STACK/data"; do
            [[ -n $o ]] || { fact "app:${a%/data}" data 'the share appdata is not on the disk'; continue; }
            fact "app:${a%/data}" data "$(done_is "$(from_repository "$o" "$a")")"
        done
    else
        # a share into an empty one, and the one app that has no unit of its own on the disk: out of the share appdata
        share "$XSHARE" move.s5_shares || return 2
        st=$(state_of "Shares/$XSHARE"); r='no state of it on the disk'
        [[ -z $st ]] || r=$(bring "$(jq -cn --arg p "/mnt/user/$XSHARE" --arg s "usb:$(usb_key):s:$st" '{kind: "files", path: $p, snap: $s, mode: "swap"}')")
        fact "share:$XSHARE" data "$(done_is "$r")"
        probe_files "/mnt/user/$XSHARE" | while IFS= read -r a; do printf 'share:%s\tfile\t%s\n' "$XSHARE" "$a"; done >> "$OUT/facts.tsv"
        st=$(state_of Shares/appdata); r='the share appdata has no state on the disk'
        [[ -z $st ]] || r=$(bring "$(jq -cn --arg p "/mnt/user/appdata/$PG" --arg s "usb:$(usb_key):s:$st" '{kind: "files", path: $p, snap: $s, mode: "swap"}')")
        fact "app:$PG" data "$(done_is "$r")"
    fi
}
data() {
    local rpw key sec n
    in_room; IFS= read -r rpw; IFS= read -r key; IFS= read -r sec
    D=$(data_dir); [[ -d $D ]] || { say "no office"; return 2; }
    if [[ $LEG == s3 ]]; then data_s3 || return 2; else data_disk || return 2; fi
    say "the secrets, looked for in everything that came back"
    fact repo secret:password "$(words_in "$(probe_secret "$rpw")")"
    [[ $LEG != s3 ]] || fact repo secret:key "$(words_in "$sec")"
    # the same search for two things that are there: a word in a file, and a value only a packed dump has in clear
    n=$(words_in uso-dead-beacon); fact repo control:file "$n"
    n=$(words_in "INSERT INTO \`t\` VALUES" gz); fact repo control:dump "$n"
    return 0
}
# words_in <words> [gz]  -> in how many files of what came back they stand; gz: only in packed ones. The words are never an argument
words_in() {
    local d=(/mnt/user/$SHARE/backup /mnt/user/$SHARE/restore /mnt/user/appdata/uso-dead-* "/mnt/user/$XSHARE") f n=0
    [[ ${2:-} == gz ]] || n=$(($(grep -ralF -f <(printf '%s\n' "$1") "${d[@]}" 2>/dev/null | wc -l)))
    while IFS= read -r -d '' f; do gzip -dcq "$f" 2>/dev/null | grep -qaF -f <(printf '%s\n' "$1") && n=$((n + 1)); done < <(find "${d[@]}" -type f -name '*.gz' -print0 2>/dev/null)
    echo "$n"
}

# bring <request>  -> one «Restore…» of Mr. Restori's, as its dialog does it: looked at until nothing is measured any more, then started
# with what was shown. ok | warnings | blocked <why> | refused <why> | failed <step> <why>
bring() {
    local p q id r i
    for ((i = 0; i < 90; i++)); do
        disk_seen
        p=$(php "$HERE/ask.php" --wait 180 restore.preview "$1")
        jq -e .ok <<< "$p" >/dev/null 2>&1 || { echo "refused $(jq -r '.error.key // "no answer"' <<< "$p" 2>/dev/null)"; return; }
        [[ $(jq -r '.preview.sizes.measuring // false' <<< "$p") == true ]] || break
        sleep 2
    done
    r=$(jq -r '[.preview.blockers[].key] | join(" ")' <<< "$p"); [[ -z $r ]] || { echo "blocked $r"; return; }
    [[ ${2:-} == look ]] && { echo open; return; }
    jq -r '.preview.after[]? | .key' <<< "$p" > "$HERE/after.txt"; jq -r '[.preview.after[]? | select(.key == "after.pick_folder") | .params.path][0] // empty' <<< "$p" > "$HERE/picked.txt"
    q=$(php "$HERE/ask.php" --wait 180 restore.start "$(jq -c --argjson r "$1" '$r + {stamp: .preview.stamp, token: .preview.token}' <<< "$p")")
    id=$(jq -r '.id // empty' <<< "$q" 2>/dev/null); [[ $id =~ ^[0-9]{8}-[0-9]{6}-[0-9a-f]+$ ]] || { echo "refused $(jq -r '.error.key // "no answer"' <<< "$q" 2>/dev/null)"; return; }
    for ((i = 0; i < 900; i++)); do
        disk_seen
        r=$(jq -r '.result // empty' "$D/restore/$id/journal.json" 2>/dev/null); [[ -n $r && $r != queued && $r != running ]] && break; sleep 1
    done
    case $r in ok|warnings) echo "$r" ;; *) echo "failed $(jq -r '[.steps[] | select(.state == "failed")][0] as $s | "\($s.do // "") \($s.note // .reason // .result)"' "$D/restore/$id/journal.json" 2>/dev/null | cut -c1-200)" ;; esac
}
told() { local k; for k; do grep -qxF "$k" "$HERE/after.txt" 2>/dev/null && { echo "$k"; return; }; done; echo -; }      # <text>…: the dialog said one of them: then that step has a text
# set_up <unit on the disk>: «Set up here…» of an app, a stack or a VM from its newest state on a disk of plain files
set_up() {
    local st; st=$(state_of "$1"); [[ -n $st ]] || { echo 'no state of it on the disk'; return; }
    bring "$(jq -cn --arg t "$(usb_key)" --arg u "$1" --arg s "$st" '{kind: "target_start", usb: $t, unit: $u, state: $s}')" "${2:-}"
}

# picked <app>: its package is not on the disk (the user's own rule leaves it out), so there is nothing to set up from. The folder alone, as the page
# offers it: «States…» → «Browse…» → into the restore folder, from there the person moves it to its place
picked() {
    local r f to=/mnt/user/appdata/$1 st; st=$(state_of "Apps/$1"); [[ -n $st ]] || { echo 'no state of it on the disk'; return; }
    r=$(bring "$(jq -cn --arg t "$(usb_key)" --arg u "Apps/$1" --arg s "$st" --arg i "appdata/$1" '{kind: "pick", usb: $t, unit: $u, ksnap: $s, items: [$i], mode: "folder"}')")
    [[ $r == ok || $r == warnings ]] || { echo "$r"; return; }
    f=$(< "$HERE/picked.txt"); [[ $f == /mnt/user/$SHARE/restore/?* && $f != *..* && -d $f/appdata/$1 && ! -L $f/appdata/$1 ]] || { echo "the office does not say where it lies (${f:-nothing})"; return; }
    [[ ! -e $to ]] || { echo "$to is there already"; return; }
    mv "$f/appdata/$1" "$to" || { echo 'not moved to its place'; return; }
    hand "$(told after.pick_folder)" "the folder of $1 moved from the restore folder to appdata" >&2
    echo "$r"
}

page_up() { [[ -n $(probe_page "$1") ]]; }
look_at() {         # <app> <way>: what it answers now, as facts «<what>:<way>»
    local a=$1 k b; k=$(probe_kind "$a")
    docker inspect "$([[ $a == "$STACK" ]] && echo "$FRONT" || echo "$a")" >/dev/null 2>&1 || { fact "app:$a" "runs:$2" 'not there'; return 0; }
    case $k in
        web) until_ok 30 page_up $WEBPORT; fact "app:$a" "page:$2" "$(probe_page $WEBPORT)" ;;
        stack) until_ok 30 page_up $STACKPORT; fact "app:$a" "page:$2" "$(probe_page $STACKPORT)" ;;
        mariadb|postgres) until_ok 120 probe_ready "$a" "$k"; for b in $(probe_bases "$a"); do fact "app:$a" "rows:$2:$b" "$(probe_rows "$a" "$k" "$b")"; done ;;
    esac
    if [[ $k == stack ]]; then fact "app:$a" "runs:$2" "$(probe_runs "$FRONT") / $(probe_runs "$BACK")"; else fact "app:$a" "runs:$2" "$(probe_runs "$a")"; fi
}
apps() {
    local a k r f i b d
    in_room; D=$(data_dir); [[ -d $D ]] || { say "no office"; return 2; }
    [[ -x $HERE/docker-compose ]] || { say "no docker compose for the stack: the test's own fault"; return 2; }
    for f in "${1:?}"/*.tar.zst; do zstd -dcq "$f" | docker load >/dev/null || { say "an image was not loaded"; return 2; }; done
    for a in "$WEB" "$DB" "$PG" "$NODUMP" "$STACK"; do
        : > "$HERE/after.txt"
        if [[ $LEG == usb-files && $a != "$PG" ]]; then
            say "$a: «Set up here…», then made and started"
            r=$(set_up "Apps/$a"); d=$r
            [[ $a != "$NODUMP" || $r != 'blocked restore_files_start_no_package' ]] || d=$(picked "$a")
            fact "app:$a" data "$(done_is "$d")"
        else
            say "$a: «Restore…», then made and started"
            r=$(bring "$(jq -cn --arg a "$a" '{kind: "config", app: $a}')")
        fi
        fact "app:$a" config "$r"
        d=$(probe_files_of "$a"); [[ -n $d ]] && probe_files "/mnt/user/appdata/$a/$d" | while IFS= read -r f; do printf 'app:%s\tfile\t%s\n' "$a" "$f"; done >> "$OUT/facts.tsv"
        probe_config "$a" | while IFS= read -r f; do printf 'app:%s\tconfig-file\t%s\n' "$a" "$f"; done >> "$OUT/facts.tsv"
        if [[ $a == "$STACK" ]]; then
            r=$(stack_up "/mnt/user/appdata/$STACK"); fact "app:$a" up "$r"; hand "$(told after.compose_up after.usb_start_stack after.usb_start_stack_later)" "docker compose up in appdata/$STACK, from the files that came back"
        elif [[ ! -f $TPL/my-$a.xml ]]; then say "$a: no template came back, so there is nothing to add it from"      # offered all the same: «config» says it, red
        else
            probe_make "$a"; hand "$(told after.tpl_add after.usb_start_app)" "Docker → Add Container → template $a → Apply"
        fi
        look_at "$a" folder
    done
    # the data folder is lost and only the dump is there: an empty database, then «Restore the database…» once for each dump that is offered
    for a in "$DB" "$PG"; do
        say "$a: from the dump alone"; k=$(probe_kind "$a"); d=/mnt/user/appdata/$a
        docker inspect "$a" >/dev/null 2>&1 && [[ -d $d/data ]] || { fact "app:$a" dump 'no container or no data folder to begin with'; continue; }
        docker stop -t 30 "$a" >/dev/null; mv "$d/data" "$d/data.first" && mkdir "$d/data" && chown --reference="$d/data.first" "$d/data" && chmod --reference="$d/data.first" "$d/data" && docker start "$a" >/dev/null || return 2
        until_ok 120 probe_ready "$a" "$k" || { fact "app:$a" dump 'the empty database does not answer'; continue; }
        for b in $(probe_bases "$a"); do fact "app:$a" "rows:empty:$b" "$(probe_rows "$a" "$k" "$b")"; done
        dumps_of "$a" | while IFS= read -r f; do r=$(bring "$(jq -cn --arg a "$a" --arg f "$f" '{kind: "db", app: $a, file: $f}')" < /dev/null); fact "app:$a" "play:$f" "$r"; say "  $f: $r"; done
        look_at "$a" dump
    done
    # the one whose dumps the user keeps at home: what does the office say about them? Only looked at
    dumps_of "$NODUMP" | while IFS= read -r f; do fact "app:$NODUMP" "offers:$f" "$(bring "$(jq -cn --arg a "$NODUMP" --arg f "$f" '{kind: "db", app: $a, file: $f}')" look < /dev/null)"; done
    fact repo end done
}
vm() {
    local id='' o='' r k v iso cfg=/boot/config/domain.cfg
    in_room; D=$(data_dir); [[ -d $D ]] || { say "no office"; return 2; }
    case $LEG in
        s3) id=$(newest "/uso/.vms/$VMX") ;;
        usb-kopia) id=$(origin_of ".vms/$VMX"); o=$id ;;
        usb-files) id=$(state_of "VMs/$VMX") ;;
    esac
    [[ -n $id ]] || { say "no $VMX among the copies: VMs are only offered"; return 0; }
    vm_back() { if [[ $LEG == usb-files ]]; then set_up "VMs/$VMX" "${1:-}"; else bring "$(jq -cn --arg v "$VMX" '{kind: "vm", vm: $v}')" "${1:-}"; fi; }
    r=$(vm_back look); say "$VMX: «Restore…» without the VM service: $r"
    # the VM service makes its share for images by itself (the settings' MEDIADIR, «isos») where there is none: noted before, so that it goes again
    iso=$(sed -n 's|^MEDIADIR="/mnt/user/\([A-Za-z0-9._-]*\)/*"$|\1|p' "$cfg" | head -1)
    [[ -z $iso || -e /mnt/user/$iso || -e /mnt/cache/$iso ]] || made ds "cache/$iso" || return 2
    made service vms || return 2
    sed 's/^SERVICE="[^"]*"/SERVICE="enable"/' "$cfg" > "$cfg.uso-dead-tmp" && mv "$cfg.uso-dead-tmp" "$cfg" && emcmd cmdStatus=Apply || return 2
    until_ok 180 virsh version || { say "the VM service does not start"; return 2; }
    hand "$([[ $r == *restore_vm_service_off* ]] && echo errors.restore_vm_service_off || echo -)" "Settings → VM Manager → Enable VMs: Yes"
    say "$VMX: its disk, «Restore…», then started"
    case $LEG in
        s3) r=$(kopia_to "$id" "domains/$VMX" "domains/$VMX" "$(holes_ok domains && echo sparse)"); fact "vm:$VMX" data "$r"; hand ob.where "the disk of $VMX fetched with the command in its row" ;;
        usb-kopia) fact "vm:$VMX" data "$(done_is "$(from_repository "$o" "domains/$VMX")")" ;;
    esac
    : > "$HERE/after.txt"; r=$(vm_back); fact "vm:$VMX" config "$r"
    [[ $LEG != usb-files ]] || fact "vm:$VMX" data "$(done_is "$r")"
    hand "$(told after.vm_start after.usb_start_vm)" "VMs → $VMX → Start"
    bash "$(dirname "${BASH_SOURCE[0]}")/dead-vm.sh" values > "$HERE/values.tsv" || { say "the VM was not asked to its end"; return 2; }
    while IFS=$'\t' read -r k v; do fact "vm:$VMX" "value:$k" "$v"; done < "$HERE/values.tsv"
}
dumps_of() { jq -r --arg a "$1" '.apps[] | select(.name == $a) | .dumps[].file' "$OUT/restore.json"; }
down() { docker rm -f "$WEB" "$DB" "$PG" "$NODUMP" >/dev/null 2>&1; stack_down; }

case ${1:-} in
    images-set) images_set "${2:?folder}" ;;
    disk) disk "${2:?address}" ;;
    disk-off) disk_off ;;
    data) data ;;
    apps) apps "${2:?folder of images}" ;;
    vm) vm ;;
    down) down ;;
    self) "${@:2}" ;;                                   # the self-test: one function
    images) images "${2:?file}" "${3:-}" ;;
    bare) bare "${2:?image file}" ;;
    place) place "${2:?address}" ;;
    office) office ;;
    *) echo "dead-new.sh images <file> | images-set <folder> | bare <image file> | place <address> | office | disk <address> | data | apps <folder> | vm | disk-off | down" >&2; exit 2 ;;
esac
