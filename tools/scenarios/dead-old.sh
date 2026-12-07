#!/bin/bash
# The old server of the release test «server dead» (README.md, «Server dead»): one app with a database and one VM, each
# with a Kopia source of its own, and the backup place are backed up to the test's own bucket by the tree under test.
# Runs on the test server that plays the old one, as root; sent there by dead.sh.
#
#   dead-old.sh check <address>         may it start? reads only
#   dead-old.sh run <address> <tree>    four secrets on stdin, one a line: repository password, S3 key, S3 secret, the
#                                       database's password. Ends with the claim in $W/claim
#   dead-old.sh undo                    the server as before; the bucket stays (the new server still needs it)
#   dead-old.sh undo-target             the bucket and its key go
#   dead-old.sh foreign                 what of others' tests was seen here since the run began; nothing = undisturbed
#
# Kept apart from the office that lives here: a data folder, a staging area, mount points, a snapshot prefix and a Kopia
# container of its own, no notifications, no partner. Two things of this server are in the way and are moved aside by
# renaming, noted on the flash before it happens: the backup place (it must be UnraidSecretaryOffice/backup: a new
# server looks there) and the package inside the VM's folder. The office's agent is stopped meanwhile.
# undo looks at what is there, can be called at any time, again and again, and deletes only names that start with
# uso-dead - or the two things that lie where something was moved aside.
# Exit: 0 done, 1 failed, 2 refused (nothing changed), 3 undone, but not all is as before.
set -u
PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin
readonly W=/tmp/uso-dead-old
readonly JN=/boot/config/plugins/uso-dead-old           # the journal: files, each written and flushed before its step
readonly PL=unraid-secretary-office
readonly POOL=/mnt/cache
readonly PLACE=$POOL/UnraidSecretaryOffice
readonly APP=uso-dead-db
readonly KOPIA=uso-dead-kopia
readonly VM=uso-vm-plain                                # a throw-away VM that exists here already: none is defined for the test
readonly VMDIR=$POOL/domains/$VM
readonly BUCKET=uso-dead
readonly MINIO=uso-minio
readonly ROOT=/mnt/addons/uso-dead
readonly STAGE=/run/uso-dead-stage
readonly KIMG=ghcr.io/imagegenius/kopia:latest
readonly DIMG=mariadb:11
readonly TPL=/boot/config/plugins/dockerMan/templates-user/my-$APP.xml
readonly US=/boot/config/plugins/user.scripts/scripts  # an engine outside the plugin's folder: its setup leaves a User Script here

say() { printf '%s %s\n' "$(date +%T)" "$*"; }
no() { say "NO: $*"; NO=1; }
note() { mkdir -p "$JN" && printf '%s\n' "${2:-}" > "$JN/$1" && sync -f "$JN"; }       # before the step
noted() { [[ -f $JN/$1 ]]; }
live_data() { sed -n 's/^DATA_DIR="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "/boot/config/plugins/$PL/$PL.cfg" | tail -1; }
ct() { docker inspect -f '{{.State.Running}}' "$1" 2>/dev/null; }
engine() { env -u XDG_RUNTIME_DIR UB_DATA="$W/data/unraid-backup" UB_STAGE="$STAGE" UB_NO_NOTIFY=1 UB_PARTNER_DIR="$W/none" UB_PARTNER_PAIRS="$W/none/pairs.json" bash "$W/tree/backup/$1" "${@:2}" 7>&- 8>&-; }
# without stdin: docker exec -i would swallow what the caller still wants to read (the secrets, a list)
mc() { timeout 60 docker exec "$MINIO" sh -c 'mc alias set local http://127.0.0.1:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null 2>&1 && mc "$@"' sh "$@"; }
snaps() { zfs list -H -t snapshot -o name | grep -E '^[^@]+@uso-dead-[0-9]{8}-[0-9]{4}$'; }
until_ok() { local n=$1; shift; while ((n-- > 0)); do "$@" >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }

# Others' tests on this server since the run began: a suite or an engine that isn't this run's, loop devices that came or went.
# Looked at before and after the long steps and at the test's end; kept beside this script, which outlives undo.
SEEN=$(cd "$(dirname "$0")" && pwd)/disturbed
foreign_look() {
    ps -eo pid=,args= | grep -E '[t]ests/run\.php|[r]un-local\.sh|/backup/[b]ackup\.sh|/backup/[s]etup\.sh' | grep -vF "$W/tree/" | cut -c1-160 | sed "s/^ */$(date +%T) $1: process /" >> "$SEEN.txt"
    losetup -a | sort | diff "$SEEN.loops" - | sed -n "s/^>/$(date +%T) $1: new loop device/p; s/^</$(date +%T) $1: loop device gone/p" >> "$SEEN.txt"
}
foreign() { [[ -f $SEEN.loops ]] || { echo "nobody looked: the run did not begin"; return 0; }; foreign_look 'at the end'; sort -u -k2 "$SEEN.txt" | sort; }

# what must be the same afterwards (the office's own data folder is left out: its agent goes on writing there)
looks() {
    docker ps -a --no-trunc --format '{{.Names}} {{.ID}} {{.State}}' | grep -v "^uso-dead" | sort
    docker images --no-trunc --format '{{.ID}} {{.Repository}}:{{.Tag}}' | sort
    zfs list -H -o name,guid,mounted,mountpoint
    zfs list -H -t snapshot -o name,guid | grep -vE '@uso-dead-[0-9]{8}-[0-9]{4}\s'
    (cd "$PLACE" && find . -mindepth 1 \( -path ./.uso-base-aside -o -path ./.uso-dead-park \) -prune -o -mindepth 1 -printf '%P %y %s %m %U:%G %T@ %i\n' | sort | md5sum)
    (cd "$POOL/domains" && find . -mindepth 1 -path ./.uso-base-aside -prune -o -mindepth 1 ! -path "./$VM" -printf '%P %y %s %m %U:%G %T@ %i\n' | sort | md5sum)
    ls -A "$POOL/appdata"
    (cd /boot/config && find . -path ./plugins/uso-dead-old -prune -o -type f ! -name random-seed ! -path "./plugins/$PL/*mirror*" -exec md5sum {} + | sort -k2 | md5sum)
}

guards() {
    local l d; NO=
    [[ $(id -u) == 0 ]] || no "not root"
    ip -o -4 addr | grep -qF "inet $1/" || { no "this server does not have the address $1"; return 1; }
    [[ -d $JN ]] && no "a journal is open in $JN: undo first"
    grep -q '^fsState="Started"' /var/local/emhttp/var.ini || no "the array is not started"
    grep -q '^mdResyncPos="0"' /var/local/emhttp/var.ini || no "an array operation runs"
    grep -q '^shareMoverActive="no"' /var/local/emhttp/var.ini || no "the mover runs"
    l=$(ps -eo pid=,args= | grep -E '[t]ests/run\.php|[r]un-local\.sh|/backup/[b]ackup\.sh|/backup/[s]etup\.sh|[a]gent\.php job |[z]fs (send|recv|rename|rollback)|[p]lugin (install|update|remove)' | head -3)
    [[ -n $l ]] && no "busy: $l"
    [[ -n $(atq) ]] && no "jobs wait in atd's queue"
    exec 8<>/tmp/uso-scenarios.lock; flock -n 8 || no "a scenario run holds /tmp/uso-scenarios.lock"
    l=$(cat /boot/config/plugins/$PL/*.cron 2>/dev/null | awk -v now="$(date '+%H %M')" 'BEGIN { split(now, n, " ") } $1 ~ /^[0-9]+$/ && $2 ~ /^[0-9]+$/ { in_ = ($2 * 60 + $1 - n[1] * 60 - n[2] + 1440) % 1440; if (in_ <= 30) print }')
    [[ -n $l ]] && no "due within 30 minutes: $l"
    timeout 20 docker info >/dev/null 2>&1 || { no "Docker does not answer"; return 1; }
    [[ $(ct "$MINIO") == true ]] || no "$MINIO (the test's S3) does not run"
    for l in "$KIMG" "$DIMG"; do docker image inspect "$l" >/dev/null 2>&1 || no "the image $l is not here"; done
    [[ -n $(docker ps -aq --filter name=uso-dead) ]] && no "a container of an earlier run is left"
    [[ -n $(snaps) ]] && no "snapshots of an earlier run are left"
    for l in "$POOL/appdata/$APP" "$POOL/appdata/$KOPIA" "$PLACE/.uso-dead-park" "$VMDIR/.uso-dead-park" "$ROOT" "$W" "$TPL"; do [[ -e $l ]] && no "left over: $l"; done
    for l in "$US/${PL}_backup" "$US/unraid-backup"; do [[ -e $l ]] && no "a User Script of an office is here, the setup would change it: $l"; done
    mc ls "local/$BUCKET" >/dev/null 2>&1 && no "the bucket $BUCKET is left over"
    [[ -d $PLACE && -f $VMDIR/vdisk1.img ]] || no "no share UnraidSecretaryOffice, or no VM $VM"
    d=$(df --output=avail -B1G "$POOL" | tail -1); ((d >= 15)) || no "only $d GB free on the pool"
    d=$(awk '/^MemAvailable/ { print int($2 / 1024) }' /proc/meminfo); ((d >= 450)) || no "only $d MB of memory available"
    d=$(df --output=avail -BM /tmp | tail -1 | tr -dc 0-9); ((d >= 200)) || no "only $d MB free in /tmp"
    [[ -z $NO ]]
}

kopia_secret() {    # <repository password>, <key>, <secret>, then Kopia's arguments: no secret is ever an argument of a process
    local pw=$1 k=$2 s=$3; shift 3
    printf '%s\n%s\n%s\n' "$pw" "$k" "$s" | timeout 180 docker exec -i "$KOPIA" sh -c 'IFS= read -r KOPIA_PASSWORD; IFS= read -r AWS_ACCESS_KEY_ID; IFS= read -r AWS_SECRET_ACCESS_KEY
        export KOPIA_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; exec kopia --no-progress "$@"' sh "$@"
}

run() {
    local ip=$1 tree=$2 rpw key sec dpw d i
    IFS= read -r rpw; IFS= read -r key; IFS= read -r sec; IFS= read -r dpw      # first: nothing may read before this
    guards "$ip" < /dev/null || return 2
    [[ ${#rpw} -ge 20 && $key == USODEAD* && ${#sec} -ge 20 && ${#dpw} -ge 20 && -f $tree/backup/backup.sh ]] || { say "no secrets or no tree"; return 2; }
    mkdir -p "$JN" && looks > "$JN/looks.before" && sync -f "$JN" || return 1
    note open "$(date '+%F %T')" || return 1
    losetup -a | sort > "$SEEN.loops"; : > "$SEEN.txt"
    mkdir -m 700 "$W" && mkdir -m 700 "$W/data" "$W/data/unraid-backup" "$W/none" "$W/claim" && mv "$tree" "$W/tree" || return 1

    say "the office's agent off, the backup place and the VM's package aside"
    d=$(cat /var/run/$PL/supervisor.pid 2>/dev/null); if [[ -n $d ]] && kill -0 "$d" 2>/dev/null; then note agent on || return 1; fi
    bash /usr/local/emhttp/plugins/$PL/scripts/agent.sh stop >/dev/null 2>&1
    exec 7<>"$(live_data)/unraid-backup/state/lock"; flock -n 7 || { say "the office's own backup holds its lock"; return 1; }
    note place "$(stat -c %i "$PLACE/backup" 2>/dev/null)" || return 1
    mkdir -m 700 "$PLACE/.uso-dead-park" && { [[ ! -e $PLACE/backup ]] || mv "$PLACE/backup" "$PLACE/.uso-dead-park/backup"; } || return 1
    note vm "$(stat -c %i "$VMDIR/.uso-backup" 2>/dev/null)" || return 1
    mkdir -m 700 "$VMDIR/.uso-dead-park" && { [[ ! -e $VMDIR/.uso-backup ]] || mv "$VMDIR/.uso-backup" "$VMDIR/.uso-dead-park/.uso-backup"; } || return 1

    say "the target: a bucket of its own without lock days, a key that sees nothing else"
    note target "$BUCKET" || return 1
    mc mb "local/$BUCKET" >/dev/null || return 1
    printf '{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["s3:*"],"Resource":["arn:aws:s3:::%s","arn:aws:s3:::%s/*"]}]}' "$BUCKET" "$BUCKET" \
        | docker exec -i "$MINIO" sh -c 'cat > /tmp/uso-dead-policy.json' || return 1
    printf '%s\n%s\n' "$key" "$sec" | docker exec -i "$MINIO" sh -c 'IFS= read -r k; IFS= read -r s; mc alias set local http://127.0.0.1:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null 2>&1
        mc admin user svcacct add local "$MINIO_ROOT_USER" --access-key "$k" --secret-key "$s" --policy /tmp/uso-dead-policy.json >/dev/null 2>&1; rc=$?; rm -f /tmp/uso-dead-policy.json; exit $rc' || { say "no key made"; return 1; }

    say "the app $APP and the test's own Kopia"
    mkdir -p "$ROOT/snapshots" "$ROOT/btrfs-snap" "$POOL/appdata/$KOPIA/cache" "$POOL/appdata/$APP/data" || return 1
    note tpl "$TPL" && template "$dpw" > "$TPL" && sync -f "$TPL" || return 1
    /usr/local/emhttp/plugins/dynamix.docker.manager/scripts/rebuild_container "$APP" < /dev/null > "$W/rebuild.out" 2>&1       # what «Apply» on Unraid's Docker page does
    docker start "$APP" >/dev/null || { say "Unraid made no container from $TPL"; return 1; }
    docker run -d --name "$KOPIA" --hostname kopia --network bridge --label net.unraid.docker.icon=/plugins/dynamix.docker.manager/images/question.png \
        -e PUID=0 -e PGID=0 -e UMASK=022 -e KOPIA_PERSIST_CREDENTIALS_ON_CONNECT=true --env-file <(printf 'USERNAME=uso-dead\nPASSWORD=%s\n' "$dpw") \
        -v "/mnt/user/appdata/$KOPIA:/config" -v "/mnt/user/appdata/$KOPIA/cache:/cache" -v "$ROOT/snapshots:/uso:ro,slave" "$KIMG" >/dev/null || return 1
    until_ok 90 docker exec "$APP" sh -c 'MYSQL_PWD=$MARIADB_ROOT_PASSWORD mariadb -h127.0.0.1 -uroot -e "select 1"' || { say "$APP does not answer"; return 1; }
    { echo 'use dead; create table t (id int primary key, v varchar(64));'
      for ((i = 1; i <= 1000; i++)); do echo "insert into t values ($i, sha2($i, 256));"; done; } \
        | docker exec -i "$APP" sh -c 'MYSQL_PWD=$MARIADB_ROOT_PASSWORD mariadb -uroot' || return 1
    until_ok 60 docker exec "$KOPIA" kopia --version || return 1
    kopia_secret "$rpw" "$key" "$sec" repository create s3 --bucket="$BUCKET" --prefix=repo/ --endpoint="$ip:9010" --disable-tls \
        --override-username=root --override-hostname=kopia >"$W/repo.out" 2>&1 || { say "no repository made: $(tail -2 "$W/repo.out" | tr '\n' ' ')"; return 1; }
    docker restart -t 10 "$KOPIA" >/dev/null
    until_ok 90 docker exec "$KOPIA" kopia repository status --json || { say "Kopia is not connected after its restart"; return 1; }

    foreign_look "before the setup"
    say "the setup: only the set is on"
    local ub=$W/data/unraid-backup
    engine setup.sh --plan > "$W/plan.out" 2>&1 || { say "the plan failed: $(tail -3 "$W/plan.out" | tr '\n' ' ')"; return 1; }
    decisions < "$ub/state/setup-plan.json" > "$W/decisions.json" || return 1
    engine setup.sh --apply="$W/decisions.json" > "$W/apply.out" 2>&1; i=$?
    [[ $i == 0 && $(jq -r .result "$ub/state/setup-status.json") == ok ]] \
        || { say "the setup failed ($i): $(jq -r '[.messages[] | select(.level != "ok" and .level != "hint") | .text] | join("; ")' "$ub/state/setup-status.json" 2>/dev/null | cut -c1-600)"; return 1; }
    [[ $(grep -c '^kopia = yes' "$ub/settings.ini") == 2 && $(grep -c '^mode = kopia' "$ub/settings.ini") == 1 ]] || { say "settings.ini is not what was decided"; return 1; }

    say "the backup run"
    foreign_look "before the backup"
    engine backup.sh > "$W/run.out" 2>&1; i=$?
    foreign_look "after the backup"
    say "ended with $i, $(jq -r '"\(.result) \(.message // "")"' "$ub/state/status.json")"
    claim || return 1
    case $(jq -r .result "$ub/state/status.json") in ok|warnings) return 0 ;; esac
    return 1
}
template() {        # <password>  -> the app's template, as Unraid's «Add Container» writes it; nothing in it needs escaping
    cat << EOF
<?xml version="1.0"?>
<Container version="2">
  <Name>$APP</Name>
  <Repository>$DIMG</Repository>
  <Registry>https://hub.docker.com/_/mariadb</Registry>
  <Network>bridge</Network>
  <MyIP/>
  <Shell>bash</Shell>
  <Privileged>false</Privileged>
  <Support/>
  <Project/>
  <Overview>A database of the release test «server dead».</Overview>
  <Category>Tools:</Category>
  <WebUI/>
  <TemplateURL/>
  <Icon>/plugins/dynamix.docker.manager/images/question.png</Icon>
  <ExtraParams/>
  <PostArgs>--innodb-buffer-pool-size=16M --performance-schema=OFF</PostArgs>
  <CPUset/>
  <DateInstalled>$(date +%s)</DateInstalled>
  <DonateText/>
  <DonateLink/>
  <Requires/>
  <Config Name="Data" Target="/var/lib/mysql" Default="" Mode="rw" Description="" Type="Path" Display="always" Required="true" Mask="false">/mnt/user/appdata/$APP/data</Config>
  <Config Name="MARIADB_ROOT_PASSWORD" Target="MARIADB_ROOT_PASSWORD" Default="" Mode="" Description="" Type="Variable" Display="always" Required="true" Mask="true">$1</Config>
  <Config Name="MARIADB_DATABASE" Target="MARIADB_DATABASE" Default="" Mode="" Description="" Type="Variable" Display="always" Required="false" Mask="false">dead</Config>
</Container>
EOF
}
# the plan's proposals → what is decided: the app, the VM and the place, nothing else
decisions() {
    jq --arg app "$APP" --arg vm "$VM" --arg k "$KOPIA" --arg root "$ROOT" '
        ([.containers[].name] - [$app, $k]) as $others | ([.vms[].name] - [$vm]) as $vms
        | .P | with_entries(select(.key | test("^(dump|nextcloud|app|partner)\\||\\|(partner|partner_place)$") | not))
        | with_entries(if (.key | test("^share\\|.*\\|mode$")) then .value = "off" else . end)
        | reduce $vms[] as $v (.; .["vm|\($v)|mode"] = "off" | .["vm|\($v)|prepare"] = "none")
        | . + {"share|appdata|mode": "snapshot", "share|domains|mode": "snapshot", "share|UnraidSecretaryOffice|mode": "kopia",
               "share|UnraidSecretaryOffice|kopia_ignore": ["/.uso-base-aside/", "/.uso-dead-park/", "/restore/"],
               "general|snap_prefix": "uso-dead-", "general|mount_root": "\($root)/snapshots", "general|view_root": "\($root)/btrfs-snap",
               "general|dumps_share": "UnraidSecretaryOffice", "general|keep_mounts": "no",
               "docker|stop": "none", "docker|skip": $others, "docker|no_stop": [], "docker|known": ($others + [$app, $k]),
               "dump|\($app)|type": "mariadb", "app|\($app)|kopia": "yes", "app|\($app)|folder": ["appdata/\($app)"],
               "vm|\($vm)|mode": "snapshot", "vm|\($vm)|prepare": "none", "vm|\($vm)|kopia": "yes", "vm|\($vm)|folder": ["domains/\($vm)"],
               "flash|mode": "off", "libvirt|mode": "off",
               "kopia|enabled": "yes", "kopia|container": $k, "kopia|identity": "root@kopia"}'
}

# the claim: what the old office says is safe - the run's results, its settings, and Mr. Restori's own look with the same tree
claim() {
    local c=$W/claim s=$W/data/unraid-backup
    cp "$s/state/results.json" "$s/state/status.json" "$s/settings.ini" "$c/" || return 1
    mkdir -p "$W/run"
    scan "$W/tree" "$W/data" "$W/run" > "$c/restore.json" 2> "$c/scan.err" || { say "Mr. Restori's look failed: $(head -c 300 "$c/scan.err")"; return 1; }
    docker exec "$KOPIA" kopia --no-progress snapshot list --all --json 2>/dev/null \
        | jq '[.[] | {source: "\(.source.userName)@\(.source.host):\(.source.path)", id: .id, time: .startTime, files: .rootEntry.summ.files}]' > "$c/sources.json" || return 1
    docker exec "$KOPIA" kopia --no-progress policy show root@kopia:/uso/UnraidSecretaryOffice --json 2>/dev/null | jq '{ignore: .files.ignore}' > "$c/place-policy.json"
    (cd "$PLACE/backup" && find . -maxdepth 3 -printf '%P\n' | sort) > "$c/place.txt"
}
scan() {            # <tree> <data folder> <run folder> → the desk's state, by the desk's own code, without an agent
    OFFICE_DATA_DIR=$2 OFFICE_RUN_DIR=$3 OFFICE_TMP_DIR=$3 php -d date.timezone="$(sed -n 's/^timeZone="\(.*\)"/\1/p' /var/local/emhttp/var.ini)" -d display_errors=stderr -r '
        define("AGENT_LIBRARY_ONLY", 1); define("OFFICE_WEB", $argv[1] . "/public"); require $argv[1] . "/agent/agent.php";
        echo json_encode(rsScan(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);' "$1" 7>&- 8>&-
}

# a folder of the test's, by its exact name; never with something mounted below it
gone() {
    case ${1:?} in
        "$POOL/appdata/$APP"|"$POOL/appdata/$KOPIA"|"$W"|"$ROOT") ;;
        "$PLACE/backup") noted place || return 1 ;;
        "$VMDIR/.uso-backup") noted vm || return 1 ;;
        *) say "refused to delete $1"; return 1 ;;
    esac
    grep -qF " $1/" /proc/mounts && { say "something is still mounted below $1"; return 1; }
    rm -rf --one-file-system -- "${1:?}"
}
put_back() {        # <note> <folder> <name>: what was moved aside is back
    local was; was=$(cat "$JN/$1" 2>/dev/null)
    noted "$1" || return 0
    if [[ -d $2/.uso-dead-park ]]; then
        if [[ -e $2/.uso-dead-park/$3 ]]; then
            [[ $(stat -c %i "$2/.uso-dead-park/$3") == "$was" ]] || { say "$2/.uso-dead-park/$3 is not what was moved aside"; return 1; }
            [[ ! -e $2/$3 ]] || gone "$2/$3" || return 1
            mv "$2/.uso-dead-park/$3" "$2/$3" || return 1
        elif [[ -z $was && -e $2/$3 ]]; then gone "$2/$3" || return 1
        fi
        rmdir "$2/.uso-dead-park" || return 1
    fi
    [[ -z $was || $(stat -c %i "$2/$3" 2>/dev/null) == "$was" ]] || { say "$2/$3 is not the old one"; return 1; }
}
user_script_gone() {    # only the one that starts this test's own tree, and only its two files
    local d=$US/${PL}_backup
    [[ -e $d ]] || return 0
    grep -qxF "exec \"$W/tree/backup/backup.sh\" \"\$@\"" "$d/script" 2>/dev/null || { say "$d is not this test's: it stays"; return 1; }
    rm -f "$d/script" "$d/name" && rmdir "$d" && sync -f "$US"
}
undo() {
    local rc=0 p s m f
    [[ -d $JN ]] || { say "no journal: nothing to undo here"; return 0; }
    if noted open; then
        p=$(ps -eo pid=,args= | awk -v w="$W/tree/backup/" 'index($0, w) && !/awk/ { print $1 }')
        [[ -n $p ]] && { say "the test's run is ended"; kill -TERM $p 2>/dev/null; for ((s = 0; s < 90; s++)); do kill -0 $p 2>/dev/null || break; sleep 1; done; }
        [[ -f $W/tree/backup/backup.sh && -f $W/data/unraid-backup/settings.ini ]] && engine backup.sh --unmount >/dev/null 2>&1
        docker rm -f "$APP" "$KOPIA" >/dev/null 2>&1
        noted tpl && { rm -f "$TPL" && sync -f "${TPL%/*}" || rc=1; }
        while read -r m; do umount "$m" 2>/dev/null || { sleep 2; umount "$m" || rc=1; }; done < <(awk -v a="$ROOT/" -v b="$STAGE" 'index($2, a) == 1 || $2 == b { print $2 }' /proc/mounts | sort -r)
        rmdir "$STAGE" 2>/dev/null
        while read -r s; do zfs destroy "$s" 2>/dev/null || { sleep 3; zfs destroy "$s" || rc=1; }; done < <(snaps)
        user_script_gone || rc=1
        put_back place "$PLACE" backup || rc=1
        put_back vm "$VMDIR" .uso-backup || rc=1
        for p in "$POOL/appdata/$APP" "$POOL/appdata/$KOPIA" "$ROOT" "$W"; do [[ ! -e $p ]] || gone "$p" || rc=1; done
        ((rc == 0)) || { say "not all undone: the journal stays, call undo again"; return 3; }
        looks > /tmp/uso-dead-looks.after
        if ! diff "$JN/looks.before" /tmp/uso-dead-looks.after > /tmp/uso-dead-looks.diff; then say "NOT AS BEFORE:"; head -20 /tmp/uso-dead-looks.diff; rc=3; fi
        rm -f /tmp/uso-dead-looks.after; ((rc == 0)) && rm -f /tmp/uso-dead-looks.diff
        noted agent && (cd / && env -u XDG_RUNTIME_DIR -u SSH_CLIENT -u SSH_CONNECTION -u SSH_TTY -u SSH_AUTH_SOCK setsid bash /usr/local/emhttp/plugins/$PL/scripts/agent.sh start </dev/null >/dev/null 2>&1)
        ((rc == 0)) || { say "the office runs again; the journal stays in $JN for a look"; return 3; }
    fi
    for f in place vm agent target tpl looks.before open; do rm -f "${JN:?}/$f"; done
    rmdir "$JN" || return 3
    say "the old server is as before"
}
undo_target() {
    local k rc=0
    mc rb --force "local/$BUCKET" >/dev/null 2>&1
    mc ls "local/$BUCKET" >/dev/null 2>&1 && rc=1
    while read -r k; do [[ $k == USODEAD* ]] && { mc admin user svcacct rm local "$k" >/dev/null 2>&1 || rc=1; }; done \
        < <(docker exec "$MINIO" sh -c 'mc alias set local http://127.0.0.1:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null 2>&1; mc admin user svcacct ls local "$MINIO_ROOT_USER" --json' 2>/dev/null | jq -r '.accessKey // empty')
    ((rc == 0)) || { say "the bucket or its key is still there"; return 3; }
    say "the bucket and its key are gone"
}

case ${1:-} in
    check) guards "${2:?address}" && say "free to start" || exit 2 ;;
    run) run "${2:?address}" "${3:?tree}" ;;
    decisions) decisions ;;                             # the self-test: a plan on stdin
    undo) undo ;;
    undo-target) undo_target ;;
    foreign) foreign ;;
    *) echo "dead-old.sh check <address> | run <address> <tree> | undo | undo-target | foreign" >&2; exit 2 ;;
esac
