#!/bin/bash
# The new server of the release test «server dead» (README.md, «Server dead»): inside the fresh room (dead-room.php) the
# guide «Onto a new server» is followed by hand until the office can be asked what it can bring back. Runs on the test
# server that plays the new one, as root; sent there by dead.sh into /tmp/uso-dead-new with the tree under test.
#
#   dead-new.sh images <file> [<image>]    before the room: an image (Kopia's) out of this server's Docker (no pull later)
#   dead-new.sh images-set <folder>        … and those of the set, packed
#   dead-new.sh bare <image file>          the shares, Docker, the proof that nothing is here
#   dead-new.sh place <address>            three secrets on stdin (repository password, S3 key, S3 secret): Kopia, the place
#   dead-new.sh office                     the office from the tree under test, Mr. Restori hired and asked
#   dead-new.sh data                       the same secrets on stdin: every name in the repository listed, the set's data fetched in
#                                          Kopia itself and put where it belongs, the secrets looked for in what came back
#   dead-new.sh apps <folder of images>    each app back through «Restore…» and Unraid's Docker page, then looked at: running? its
#                                          data? Then once more from an empty database and the dump alone
#   dead-new.sh vm                         the VM that boots, when the repository has it: VM service on, its disk fetched, «Restore…», started, asked
#   dead-new.sh down                       the set's containers and network away
#
# data and apps only write down what they saw ($OUT/facts.tsv: unit, what, value; $OUT/repo-files.tsv): dead-compare.mjs on the
# Mac knows what it should be. The test's expected values are never on this server.
#
# Every step a person does outside the office is counted by hand(): what, and which text of ours says so. A step no text
# mentions is marked «-». Everything this makes at the top of a disk or on the flash is noted with the room first.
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

# ------------------------------------------------------------------------------------------- the set comes back and runs
fact() { printf '%s\t%s\t%s\n' "$1" "$2" "$(tr '\t\n' '  ' <<< "$3" | sed 's/ *$//')" >> "$OUT/facts.tsv"; }      # <unit> <what> <value>
newest() { jq -r --arg p "$1" '[.[] | select(.source.path == $p)] | sort_by(.startTime) | last | .id // empty' "$HERE/list.json"; }
kopia_back() { timeout 900 docker exec kopia kopia --no-progress snapshot restore "$1" "/uso-restore/$2" > "$HERE/restore-$2.out" 2>&1 < /dev/null; }      # <id> <folder>
data() {
    local rpw key sec src id a from=/mnt/user/$SHARE/restore/kopia to=/mnt/user/appdata t n
    in_room; IFS= read -r rpw; IFS= read -r key; IFS= read -r sec
    : > "$OUT/facts.tsv"; : > "$OUT/repo-files.tsv"
    say "every name in the repository"
    while IFS=$'\t' read -r src id; do
        timeout 300 docker exec kopia kopia --no-progress ls -r "$id" < /dev/null 2> "$HERE/ls.err" | sed 's|/$||' | awk -v s="$src" '{ print s "\t" $0 }' >> "$OUT/repo-files.tsv"
        ((PIPESTATUS[0] == 0)) || { say "Kopia does not list $src: $(tail -1 "$HERE/ls.err")"; return 2; }
    done < <(jq -r '.[] | [.source.path, .id] | @tsv' "$HERE/list.json")
    say "$(wc -l < "$OUT/repo-files.tsv") names in $(jq length "$HERE/list.json") snapshots"
    for a in "$WEB" "$DB" "$NODUMP"; do
        id=$(newest "/uso/.apps/$a"); [[ -n $id ]] || { fact "app:$a" data 'no source of its own in the repository'; continue; }
        kopia_back "$id" "$a" || { fact "app:$a" data "Kopia could not restore it: $(tail -1 "$HERE/restore-$a.out")"; continue; }
        hand kg.unset "the data of $a restored in Kopia itself"
        [[ -d $from/$a/appdata/$a ]] || { fact "app:$a" data "its source holds no folder appdata/$a"; continue; }
        mv "$from/$a/appdata/$a" "$to/$a" && fact "app:$a" data back || return 2
        hand - "what Kopia restored moved from restore/kopia/$a/appdata/$a to appdata/$a"
    done
    id=$(newest /uso/appdata); t=''
    if [[ -n $id ]] && kopia_back "$id" appdata; then hand kg.unset "the share appdata restored in Kopia itself"; t=1; fi
    if [[ -n $t && -d $from/appdata/$PG ]]; then mv "$from/appdata/$PG" "$to/$PG" && fact "app:$PG" data back || return 2; else fact "app:$PG" data 'not in what came back of the share appdata'; fi
    # of the stack only the data: its compose file and .env are the office's to bring back
    if [[ -n $t && -d $from/appdata/$STACK/data ]]; then mkdir -p "$to/$STACK" && mv "$from/appdata/$STACK/data" "$to/$STACK/data" && fact "app:$STACK" data back || return 2; else fact "app:$STACK" data 'not in what came back of the share appdata'; fi
    [[ -n $t ]] && hand - "what Kopia restored moved from restore/kopia/appdata to appdata ($PG, $STACK)"
    say "the secrets, looked for in everything that came back"
    n=$(words_in "$rpw"); fact repo secret:password "$n"
    n=$(words_in "$sec"); fact repo secret:key "$n"
    # the same search for two things that are there: a word in a file, and a value only a packed dump has in clear
    n=$(words_in uso-dead-beacon); fact repo control:file "$n"
    n=$(words_in "INSERT INTO \`t\` VALUES" gz); fact repo control:dump "$n"
    return 0
}
# words_in <words> [gz]  -> in how many files of what came back they stand; gz: only in packed ones. The words are never an argument
words_in() {
    local d=(/mnt/user/$SHARE/backup /mnt/user/$SHARE/restore/kopia /mnt/user/appdata/uso-dead-*) f n=0
    [[ ${2:-} == gz ]] || n=$(($(grep -ralF -f <(printf '%s\n' "$1") "${d[@]}" 2>/dev/null | wc -l)))
    while IFS= read -r -d '' f; do gzip -dcq "$f" 2>/dev/null | grep -qaF -f <(printf '%s\n' "$1") && n=$((n + 1)); done < <(find "${d[@]}" -type f -name '*.gz' -print0 2>/dev/null)
    echo "$n"
}

# bring <request>  -> one «Restore…» of Mr. Restori's, as its dialog does it: looked at until nothing is measured any more, then started
# with what was shown. ok | warnings | blocked <why> | refused <why> | failed <step> <why>
bring() {
    local p q id r i
    for ((i = 0; i < 90; i++)); do
        p=$(php "$HERE/ask.php" --wait 180 restore.preview "$1")
        jq -e .ok <<< "$p" >/dev/null 2>&1 || { echo "refused $(jq -r '.error.key // "no answer"' <<< "$p" 2>/dev/null)"; return; }
        [[ $(jq -r '.preview.sizes.measuring // false' <<< "$p") == true ]] || break
        sleep 2
    done
    r=$(jq -r '[.preview.blockers[].key] | join(" ")' <<< "$p"); [[ -z $r ]] || { echo "blocked $r"; return; }
    [[ ${2:-} == look ]] && { echo open; return; }
    jq -r '.preview.after[]? | .key' <<< "$p" > "$HERE/after.txt"
    q=$(php "$HERE/ask.php" --wait 180 restore.start "$(jq -c --argjson r "$1" '$r + {stamp: .preview.stamp, token: .preview.token}' <<< "$p")")
    id=$(jq -r '.id // empty' <<< "$q" 2>/dev/null); [[ $id =~ ^[0-9]{8}-[0-9]{6}-[0-9a-f]+$ ]] || { echo "refused $(jq -r '.error.key // "no answer"' <<< "$q" 2>/dev/null)"; return; }
    for ((i = 0; i < 400; i++)); do
        r=$(jq -r '.result // empty' "$D/restore/$id/journal.json" 2>/dev/null); [[ -n $r && $r != queued && $r != running ]] && break; sleep 1
    done
    case $r in ok|warnings) echo "$r" ;; *) echo "failed $(jq -r '[.steps[] | select(.state == "failed")][0] as $s | "\($s.do // "") \($s.note // .reason // .result)"' "$D/restore/$id/journal.json" 2>/dev/null | cut -c1-200)" ;; esac
}
told() { local k; k=$(grep -m1 "^$1\$" "$HERE/after.txt" 2>/dev/null); echo "${k:--}"; }             # the dialog says what comes next: then that step has a text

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
    in_room; D=$(sed -n 's/^DATA_DIR="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "$FLASH/$PL.cfg" | tail -1); [[ -d $D ]] || { say "no office"; return 2; }
    [[ -x $HERE/docker-compose ]] || { say "no docker compose for the stack: the test's own fault"; return 2; }
    for f in "${1:?}"/*.tar.zst; do zstd -dcq "$f" | docker load >/dev/null || { say "an image was not loaded"; return 2; }; done
    for a in "$WEB" "$DB" "$PG" "$NODUMP" "$STACK"; do
        say "$a: «Restore…», then made and started"
        d=$(probe_files_of "$a"); [[ -n $d ]] && probe_files "/mnt/user/appdata/$a/$d" | while IFS= read -r f; do printf 'app:%s\tfile\t%s\n' "$a" "$f"; done >> "$OUT/facts.tsv"
        : > "$HERE/after.txt"; r=$(bring "$(jq -cn --arg a "$a" '{kind: "config", app: $a}')"); fact "app:$a" config "$r"
        probe_config "$a" | while IFS= read -r f; do printf 'app:%s\tconfig-file\t%s\n' "$a" "$f"; done >> "$OUT/facts.tsv"
        if [[ $a == "$STACK" ]]; then
            r=$(stack_up "/mnt/user/appdata/$STACK"); fact "app:$a" up "$r"; hand "$(told after.compose_up)" "docker compose up in appdata/$STACK, from the files that came back"
        else
            probe_make "$a"; hand "$(told after.tpl_add)" "Docker → Add Container → template $a → Apply"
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
    local id r k v from=/mnt/user/$SHARE/restore/kopia cfg=/boot/config/domain.cfg
    in_room; D=$(sed -n 's/^DATA_DIR="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "$FLASH/$PL.cfg" | tail -1); [[ -d $D ]] || { say "no office"; return 2; }
    id=$(newest "/uso/.vms/$VMX"); [[ -n $id ]] || { say "no $VMX in the repository: VMs are only offered"; return 0; }
    say "$VMX: the VM service on, its disk from Kopia, «Restore…», then started"
    made service vms || return 2
    sed 's/^SERVICE="[^"]*"/SERVICE="enable"/' "$cfg" > "$cfg.uso-dead-tmp" && mv "$cfg.uso-dead-tmp" "$cfg" && emcmd cmdStatus=Apply || return 2
    until_ok 180 virsh version || { say "the VM service does not start"; return 2; }
    hand - "Settings → VM Manager → Enable VMs: Yes"
    if ! kopia_back "$id" "$VMX"; then fact "vm:$VMX" data "Kopia could not restore it: $(tail -1 "$HERE/restore-$VMX.out")"
    elif [[ ! -d $from/$VMX/domains/$VMX ]]; then fact "vm:$VMX" data "its source holds no folder domains/$VMX"
    else
        hand kg.unset "the disk of $VMX restored in Kopia itself"
        mv "$from/$VMX/domains/$VMX" "/mnt/user/domains/$VMX" && fact "vm:$VMX" data back || return 2
        hand - "what Kopia restored moved from restore/kopia/$VMX/domains/$VMX to domains/$VMX"
    fi
    : > "$HERE/after.txt"; r=$(bring "$(jq -cn --arg v "$VMX" '{kind: "vm", vm: $v}')"); fact "vm:$VMX" config "$r"
    hand "$(told after.vm_start)" "VMs → $VMX → Start"
    bash "$(dirname "${BASH_SOURCE[0]}")/dead-vm.sh" values > "$HERE/values.tsv" || { say "the VM was not asked to its end"; return 2; }
    while IFS=$'\t' read -r k v; do fact "vm:$VMX" "value:$k" "$v"; done < "$HERE/values.tsv"
}
dumps_of() { jq -r --arg a "$1" '.apps[] | select(.name == $a) | .dumps[].file' "$OUT/restore.json"; }
down() { docker rm -f "$WEB" "$DB" "$PG" "$NODUMP" >/dev/null 2>&1; stack_down; }

case ${1:-} in
    images-set) images_set "${2:?folder}" ;;
    data) data ;;
    apps) apps "${2:?folder of images}" ;;
    vm) vm ;;
    down) down ;;
    self) "${@:2}" ;;                                   # the self-test: one function
    images) images "${2:?file}" "${3:-}" ;;
    bare) bare "${2:?image file}" ;;
    place) place "${2:?address}" ;;
    office) office ;;
    *) echo "dead-new.sh images <file> | images-set <folder> | bare <image file> | place <address> | office | data | apps <folder> | vm | down" >&2; exit 2 ;;
esac
