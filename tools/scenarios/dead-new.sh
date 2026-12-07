#!/bin/bash
# The new server of the release test «server dead» (README.md, «Server dead»): inside the fresh room (dead-room.php) the
# guide «Onto a new server» is followed by hand until the office can be asked what it can bring back. Runs on the test
# server that plays the new one, as root; sent there by dead.sh into /tmp/uso-dead-new with the tree under test.
#
#   dead-new.sh images <file> [<image>]    before the room: an image (Kopia's) out of this server's Docker (no pull later)
#   dead-new.sh bare <image file>          the shares, Docker, the proof that nothing is here
#   dead-new.sh place <address>            three secrets on stdin (repository password, S3 key, S3 secret): Kopia, the place
#   dead-new.sh office                     the office from the tree under test, Mr. Restori hired and asked
#
# Every step a person does outside the office is counted by hand(): what, and which text of ours says so. A step no text
# mentions is marked «-». Everything this makes at the top of a disk or on the flash is noted with the room first.
# Exit: 0 done, 1 red (the product, or the proof of freshness), 2 the test could not go on.
set -u
PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin
readonly HERE=/tmp/uso-dead-new
readonly OUT=$HERE/out
readonly TREE=$HERE/tree
readonly ROOM=/boot/config/plugins/uso-dead/dead-room.php
readonly PL=unraid-secretary-office
readonly FLASH=/boot/config/plugins/$PL
readonly KIMG=ghcr.io/imagegenius/kopia:latest
readonly SHARE=UnraidSecretaryOffice

say() { printf '%s %s\n' "$(date +%T)" "$*"; }
hand() { printf '%s\t%s\n' "$1" "$2" >> "$OUT/hand.tsv"; say "by hand: $2"; }       # <text of ours, or -> <what>
until_ok() { local n=$1; shift; while ((n-- > 0)); do "$@" >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }
made() { php "$ROOM" made "$1" "$2"; }
in_room() { [[ -f /boot/config/plugins/uso-dead/entered.mark && ! -f /boot/config/plugins/uso-dead/home.mark ]] || { say "the room is not open"; exit 2; }; }

images() { local i=${2:-$KIMG}; docker image inspect "$i" >/dev/null 2>&1 || { say "no image $i here"; return 2; }; docker save -o "${1:?}" "$i" && ls -l "$1" | awk '{ print "image saved: " int($5 / 1048576) " MB" }'; }

share() {           # Unraid's own «Add Share», as its page sends it; on this server's pool
    local n=$1
    made ds "cache/$n" || return 2
    ( SC_DIR=$HERE; KEEP_STASH=$HERE/stash; . "$HERE/states-common.sh"; . "$HERE/states-shares.sh"; share_make "$n" only cache ) || return 2
    hand move.s2_text "Shares → Add Share: $n"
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
    hand - "Settings → Docker → Enable Docker: Yes"
    say "the proof that nothing is here"
    scan > "$OUT/fresh.json" 2> "$OUT/fresh.err" || { say "the look failed: $(head -c 300 "$OUT/fresh.err")"; return 2; }
    zfs list -H -o name > "$OUT/fresh-datasets.txt"
    jq -e '(.place.found | not) and ((.apps // []) | length) == 0 and ((.vms // []) | length) == 0 and ([.shares_back[]? | select((.snaps // 0) > 0 or .kopia != null)] | length) == 0' "$OUT/fresh.json" >/dev/null \
        || { say "NOT FRESH: $(jq -c '{place: .place, apps: [.apps[]?.name], vms: [.vms[]?.name], back: [.shares_back[]?.name]}' "$OUT/fresh.json" | cut -c1-500)"; return 1; }
    grep -q 'uso-dead-park\|\.uso-dead' "$OUT/fresh.json" && { say "NOT FRESH: the office looks into the park"; return 1; }
    docker load -i "${1:?}" >/dev/null || return 2
    say "fresh: no place, no app, no VM, no earlier version"
}
place() {
    local ip=$1 rpw key sec ui id from=/mnt/user/$SHARE/restore/kopia
    in_room; IFS= read -r rpw; IFS= read -r key; IFS= read -r sec
    ui=$(openssl rand -hex 16)
    mkdir -p "$from" /mnt/user/appdata/kopia/cache /mnt/addons/$SHARE/snapshots || return 2
    docker run -d --name kopia --hostname kopia --network bridge --label net.unraid.docker.icon=/plugins/dynamix.docker.manager/images/question.png \
        -e PUID=0 -e PGID=0 -e UMASK=022 -e KOPIA_PERSIST_CREDENTIALS_ON_CONNECT=true --env-file <(printf 'USERNAME=uso-dead\nPASSWORD=%s\n' "$ui") \
        -v /mnt/user/appdata/kopia:/config -v /mnt/user/appdata/kopia/cache:/cache -v /mnt/addons/$SHARE/snapshots:/uso:ro,slave -v "$from:/uso-restore" "$KIMG" >/dev/null || return 2
    hand move.s3_kopia "Kopia installed with the same Container Path (/uso)"
    until_ok 60 docker exec kopia kopia --version || return 2
    # the wall: nothing of the old server but its S3 port
    timeout 8 bash -c "exec 3<>/dev/tcp/$ip/22" 2>/dev/null && { say "the old server can still be reached on port 22: the wall is not up"; return 2; }
    timeout 8 bash -c "exec 3<>/dev/tcp/$ip/9010" 2>/dev/null || { say "the backup target does not answer"; return 2; }
    printf '%s\n%s\n%s\n' "$rpw" "$key" "$sec" | timeout 180 docker exec -i kopia sh -c 'IFS= read -r KOPIA_PASSWORD; IFS= read -r AWS_ACCESS_KEY_ID; IFS= read -r AWS_SECRET_ACCESS_KEY
        export KOPIA_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; exec kopia --no-progress "$@"' sh repository connect s3 --bucket=uso-dead --prefix=repo/ --endpoint="$ip:9010" --disable-tls \
        --override-username=root --override-hostname=kopia > "$HERE/connect.out" 2>&1 || { say "Kopia does not connect: $(tail -2 "$HERE/connect.out" | tr '\n' ' ')"; return 2; }
    hand move.s3_kopia "Kopia connected to the same repository, its password and keys typed in"
    docker exec kopia kopia --no-progress snapshot list --all --json > "$HERE/list.json" 2>/dev/null || return 2
    jq '[.[] | {source: "\(.source.userName)@\(.source.host):\(.source.path)", id: .id, time: .startTime}]' "$HERE/list.json" > "$OUT/sources.json"
    id=$(jq -r --arg p "/uso/$SHARE" '[.[] | select(.source.path == $p)] | sort_by(.startTime) | last | .id // empty' "$HERE/list.json")
    [[ -n $id ]] || { say "the repository holds no copy of the share $SHARE"; return 1; }
    timeout 900 docker exec kopia kopia --no-progress snapshot restore "$id" "/uso-restore/$SHARE" > "$HERE/restore.out" 2>&1 || { say "Kopia could not restore it: $(tail -2 "$HERE/restore.out" | tr '\n' ' ')"; return 2; }
    hand move.s3_kopia "the share $SHARE restored in Kopia"
    [[ -d $from/$SHARE/backup ]] || { say "the copy holds no folder backup"; return 1; }
    (cd "$from/$SHARE/backup" && find . -maxdepth 3 -printf '%P\n' | sort) > "$OUT/place.txt"
    mv "$from/$SHARE/backup" "/mnt/user/$SHARE/backup" || return 2
    hand - "what Kopia restored moved from restore/kopia/$SHARE to the top of the share $SHARE"
}
office() {
    local v ver i D
    in_room
    v=$(sed -n "s/^const OFFICE_VERSION = '\([^']*\)'.*/\1/p" "$TREE/src/bootstrap.php"); ver=$(date -u +%Y.%m.%d)z
    (cd "$TREE" && bash plugin/build.sh "$v" "$ver") > "$HERE/build.out" 2>&1 || { say "the plugin was not built: $(tail -2 "$HERE/build.out" | tr '\n' ' ')"; return 2; }
    made flash "$PL" && made flash "$PL.plg" || return 2
    mkdir -p "$FLASH" && cp "$TREE/dist/$PL-$ver.txz" "$FLASH/" || return 2
    plugin install "$TREE/dist/$PL.plg" forced > "$HERE/install.out" 2>&1 < /dev/null
    [[ -f /var/log/plugins/$PL.plg ]] || { say "the office did not install: $(tail -3 "$HERE/install.out" | tr '\n' ' ')"; return 2; }
    hand move.s3_kopia "the office installed"
    until_ok 120 php "$HERE/ask.php" office.ping || { say "the agent does not answer"; return 2; }
    php "$HERE/ask.php" office.hire '{"desks":["restore"]}' > "$HERE/hire.out" || { say "Mr. Restori was not hired: $(head -c 300 "$HERE/hire.out")"; return 2; }
    for i in 1 2 3; do php "$HERE/ask.php" --wait 180 restore.refresh > "$HERE/refresh.out" && break; sleep 5; done
    jq -e .ok "$HERE/refresh.out" >/dev/null || { say "Mr. Restori does not look: $(head -c 300 "$HERE/refresh.out")"; return 2; }
    D=$(sed -n 's/^DATA_DIR="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "$FLASH/$PL.cfg" | tail -1)
    mkdir -p "$OUT/states" && cp "$D"/*.json "$OUT/states/" && cp "$D/restore.json" "$OUT/restore.json" || return 2
    printf 'office %s, engine %s, Unraid %s\n' "$v" "$(sed -n 's/^UB_VERSION="\([^"]*\)".*/\1/p' "$TREE/backup/lib/common.sh")" "$(sed -n 's/^version="\(.*\)"/\1/p' /etc/unraid-version)" > "$OUT/versions.txt"
    say "the office's look: $(jq -c '{place: .place.found, apps: [.apps[].name], vms: [.vms[].name]}' "$OUT/restore.json" | cut -c1-400)"
}

case ${1:-} in
    images) images "${2:?file}" "${3:-}" ;;
    bare) bare "${2:?image file}" ;;
    place) place "${2:?address}" ;;
    office) office ;;
    *) echo "dead-new.sh images <file> | bare <image file> | place <address> | office" >&2; exit 2 ;;
esac
