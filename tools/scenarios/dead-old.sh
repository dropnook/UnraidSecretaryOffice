#!/bin/bash
# The old server of the release test «server dead» (README.md, «Server dead»): the set (four apps, a compose stack and one VM
# that go offsite, and the things that must not) and the backup place are backed up to the test's own bucket by the tree under test.
# Runs on the test server that plays the old one, as root; sent there by dead.sh.
#
# The way the copies leave the house is $USO_DEAD_LEG: s3 (the bucket; when not set), usb-kopia or usb-files: the test's USB disk
# ($USO_DEAD_SERIAL, about $USO_DEAD_GB GB), made a backup target by the office's own code (dead-target.php).
#
#   dead-old.sh check <address>         may it start? reads only
#   dead-old.sh run <address> <tree> [<shape 1-4>]    four secrets on stdin, one a line: repository password, S3 key, S3 secret, the
#                                       databases' password. Ends with the claim in $W/claim. The shape: how the user's rule
#                                       that keeps the dumps of one app at home is written (shape() below). Without one: the
#                                       small set, one app and the VM (dead.sh hold)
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
. "$(dirname "${BASH_SOURCE[0]}")/dead-probe.sh"       # the names and images of the set, and how it is looked at
readonly W=/tmp/uso-dead-old
readonly JN=/boot/config/plugins/uso-dead-old           # the journal: files, each written and flushed before its step
readonly PL=unraid-secretary-office
readonly POOL=/mnt/cache
readonly PLACE=$POOL/UnraidSecretaryOffice
readonly EVERY=("$WEB" "$DB" "$PG" "$NODUMP" "$OFF")    # the apps made from a template; OFF is switched off in the office
SHAPE=0
LEG=${USO_DEAD_LEG:-s3}
[[ $LEG == s3 || $LEG == usb-kopia || $LEG == usb-files ]] || { echo "no leg $LEG"; exit 2; }
SERIAL=${USO_DEAD_SERIAL:-} GB=${USO_DEAD_GB:-}
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
VMSH=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/dead-vm.sh
readonly VMX_EXPECT=$W/vm-expect.json
set_vms() { if ((SHAPE)) && [[ -s $VMX_EXPECT ]]; then echo "$VM $VMX"; else echo "$VM"; fi; }
set_apps() { if ((SHAPE)); then echo "$WEB" "$DB" "$PG" "$NODUMP" "$OFF"; else echo "$DB"; fi; }
# with a Kopia source of their own; the rest goes with the share. On a disk of plain files the stack has its own place too: «Set up here…» is for such
set_own() { if ((SHAPE == 0)); then echo "$DB"; elif [[ $LEG == usb-files ]]; then echo "$WEB" "$DB" "$NODUMP" "$STACK"; else echo "$WEB" "$DB" "$NODUMP"; fi; }
readonly LOCAL=$POOL/domains/uso-dead-local             # a folder in a share that is only backed up locally
readonly KOPIA=uso-dead-kopia
readonly VM=uso-vm-plain                                # a throw-away VM that exists here already: none is defined for the test
readonly VMDIR=$POOL/domains/$VM
readonly BUCKET=uso-dead
readonly MINIO=uso-minio
readonly ROOT=/mnt/addons/uso-dead
readonly STAGE=/run/uso-dead-stage
readonly KIMG=ghcr.io/imagegenius/kopia:latest
readonly US=/boot/config/plugins/user.scripts/scripts  # an engine outside the plugin's folder: its setup leaves a User Script here

say() { printf '%s %s\n' "$(date +%T)" "$*"; }
no() { say "NO: $*"; NO=1; }
note() { mkdir -p "$JN" && printf '%s\n' "${2:-}" > "$JN/$1" && sync -f "$JN"; }       # before the step
noted() { [[ -f $JN/$1 ]]; }
live_data() { sed -n 's/^DATA_DIR="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "/boot/config/plugins/$PL/$PL.cfg" | tail -1; }
ct() { docker inspect -f '{{.State.Running}}' "$1" 2>/dev/null; }
engine() { env -u XDG_RUNTIME_DIR UB_DATA="$W/data/unraid-backup" UB_STAGE="$STAGE" UB_NO_NOTIFY=1 UB_PARTNER_DIR="$W/none" UB_PARTNER_PAIRS="$W/none/pairs.json" UB_TGT_ROOT="$ROOT/targets" bash "$W/tree/backup/$1" "${@:2}" 7>&- 8>&-; }
share_unraid() { ( SC_DIR=$HERE; KEEP=$W/keep; KEEP_STASH=$W/keep/stash; . "$HERE/states-common.sh"; . "$HERE/states-shares.sh"; "$@" ); }      # share_make and share_remove: Unraid's own pages
target() { OFFICE_DATA_DIR=$W/data OFFICE_RUN_DIR=$W/run OFFICE_TMP_DIR=$W/run OFFICE_INBOX_DIR=$W/run/inbox php -d date.timezone="$(sed -n 's/^timeZone="\(.*\)"/\1/p' /var/local/emhttp/var.ini)" -d display_errors=stderr "$HERE/dead-target.php" "$W/tree" "$@" 7>&- 8>&-; }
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
    docker network ls --no-trunc --format '{{.Name}} {{.ID}}' | sort
    zfs list -H -o name,guid,mounted,mountpoint
    ls -A /etc/libvirt/qemu /etc/libvirt/qemu/nvram /etc/libvirt/qemu/swtpm/tpm-states 2>/dev/null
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
    if [[ $LEG == s3 ]]; then
        [[ $(ct "$MINIO") == true ]] || no "$MINIO (the test's S3) does not run"
        mc ls "local/$BUCKET" >/dev/null 2>&1 && no "the bucket $BUCKET is left over"
    else
        bash "$HERE/dead-disk.sh" guard "$SERIAL" "$GB" || no "the USB disk may not be used"
    fi
    [[ -e /boot/config/shares/$XSHARE.cfg || -e $POOL/$XSHARE ]] && no "the share $XSHARE is left over"
    docker network inspect "$LAN" >/dev/null 2>&1 && no "the network $LAN is left over"
    for l in "$KIMG" "$DIMG" "$AIMG" "$PSRC"; do docker image inspect "$l" >/dev/null 2>&1 || no "the image $l is not here"; done
    [[ -n $(docker ps -aq --filter name=uso-dead) ]] && no "a container of an earlier run is left"
    [[ -n $(snaps) ]] && no "snapshots of an earlier run are left"
    docker image inspect "$PIMG" >/dev/null 2>&1 && no "the image name $PIMG is left over"
    for l in $WEBPORT $STACKPORT; do ss -Hltn "sport = :$l" | grep -q . && no "the port $l is taken"; done
    compgen -G "$TPL/my-uso-dead-*" >/dev/null && no "a template of an earlier run is left"
    compgen -G "$POOL/appdata/uso-dead*" >/dev/null && no "an app folder of an earlier run is left"
    l=$(ls -A /mnt/user/appdata | LC_ALL=C grep -E '[][*?!\\]|^[[:space:]]|[[:space:]]$' | head -1); [[ -n $l ]] && no "a folder in appdata that can't be written as a rule: $l"
    for l in "$LOCAL" "$PLACE/.uso-dead-park" "$VMDIR/.uso-dead-park" "$ROOT" "$W"; do [[ -e $l ]] && no "left over: $l"; done
    for l in "$US/${PL}_backup" "$US/unraid-backup"; do [[ -e $l ]] && no "a User Script of an office is here, the setup would change it: $l"; done
    [[ -e $POOL/domains/$VMX ]] && no "the folder of the VM $VMX is left over"
    [[ -d $PLACE && -f $VMDIR/vdisk1.img ]] || no "no share UnraidSecretaryOffice, or no VM $VM"
    d=$(df --output=avail -B1G "$POOL" | tail -1); ((d >= 15)) || no "only $d GB free on the pool"
    d=$(awk '/^MemAvailable/ { print int($2 / 1024) }' /proc/meminfo); ((d >= 600)) || no "only $d MB of memory available"
    d=$(df --output=avail -BM /tmp | tail -1 | tr -dc 0-9); ((d >= 200)) || no "only $d MB free in /tmp"
    [[ -z $NO ]]
}

kopia_secret() {    # <repository password>, <key>, <secret>, then Kopia's arguments: no secret is ever an argument of a process
    local pw=$1 k=$2 s=$3; shift 3
    printf '%s\n%s\n%s\n' "$pw" "$k" "$s" | timeout 180 docker exec -i "$KOPIA" sh -c 'IFS= read -r KOPIA_PASSWORD; IFS= read -r AWS_ACCESS_KEY_ID; IFS= read -r AWS_SECRET_ACCESS_KEY
        export KOPIA_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; exec kopia --no-progress "$@"' sh "$@"
}

bucket() {          # <key> <secret>
    local key=$1 sec=$2
    say "the target: a bucket of its own without lock days, a key that sees nothing else"
    note target "$BUCKET" || return 1
    mc mb "local/$BUCKET" >/dev/null || return 1
    printf '{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["s3:*"],"Resource":["arn:aws:s3:::%s","arn:aws:s3:::%s/*"]}]}' "$BUCKET" "$BUCKET" \
        | docker exec -i "$MINIO" sh -c 'cat > /tmp/uso-dead-policy.json' || return 1
    printf '%s\n%s\n' "$key" "$sec" | docker exec -i "$MINIO" sh -c 'IFS= read -r k; IFS= read -r s; mc alias set local http://127.0.0.1:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null 2>&1
        mc admin user svcacct add local "$MINIO_ROOT_USER" --access-key "$k" --secret-key "$s" --policy /tmp/uso-dead-policy.json >/dev/null 2>&1; rc=$?; rm -f /tmp/uso-dead-policy.json; exit $rc' || { say "no key made"; return 1; }
}
# The disk of the two other legs. Plain files: there is a Kopia all the same, for something else and with its password kept in its own folder
# in appdata, as on many a server. Nothing of it may reach the disk
disk() {            # <repository password>
    local id
    say "the target: the USB disk, formatted by the office's own code"
    bash "$HERE/dead-disk.sh" guard "$SERIAL" "$GB" || return 1           # once more: this is the last moment
    id=$(target format "$SERIAL" "${LEG#usb-}" "$ROOT/targets") && [[ $id =~ ^[0-9a-f]{8}$ ]] || { say "the disk was not formatted"; return 1; }
    echo "$id" > "$W/target"
    if [[ $LEG == usb-kopia ]]; then
        printf '%s\n' "$1" | target repo "$id" "$KOPIA" "$ROOT/targets" || { say "no repository on the disk"; return 1; }
    else
        printf '%s\n' "$1" | timeout 180 docker exec -i "$KOPIA" sh -c 'IFS= read -r KOPIA_PASSWORD; export KOPIA_PASSWORD; exec kopia --no-progress repository create filesystem --path=/repo' > "$W/repo.out" 2>&1 \
            || { say "no other repository made: $(tail -2 "$W/repo.out" | tr '\n' ' ')"; return 1; }
        grep -rqaF -f <(probe_secret "$1") "$POOL/appdata/$KOPIA" || { say "Kopia does not keep its password here: to look for it on the disk would prove nothing"; return 1; }
    fi
}

run() {
    local ip=$1 tree=$2 rpw key sec dpw d i see=()
    IFS= read -r rpw; IFS= read -r key; IFS= read -r sec; IFS= read -r dpw      # first: nothing may read before this
    guards "$ip" < /dev/null || return 2
    [[ ${#rpw} -ge 20 ]] && { [[ $LEG != s3 ]] || [[ $key == USODEAD* && ${#sec} -ge 20 ]]; } && [[ ${#dpw} -ge 20 && -f $tree/backup/backup.sh ]] || { say "no secrets or no tree"; return 2; }
    mkdir -p "$JN" && looks > "$JN/looks.before" && sync -f "$JN" || return 1
    note open "$(date '+%F %T')" || return 1
    losetup -a | sort > "$SEEN.loops"; : > "$SEEN.txt"
    mkdir -m 700 "$W" && mkdir -m 700 "$W/data" "$W/data/unraid-backup" "$W/none" "$W/claim" "$W/run" && mv "$tree" "$W/tree" || return 1

    say "the office's agent off, the backup place and the VM's package aside"
    d=$(cat /var/run/$PL/supervisor.pid 2>/dev/null); if [[ -n $d ]] && kill -0 "$d" 2>/dev/null; then note agent on || return 1; fi
    bash /usr/local/emhttp/plugins/$PL/scripts/agent.sh stop >/dev/null 2>&1
    exec 7<>"$(live_data)/unraid-backup/state/lock"; flock -n 7 || { say "the office's own backup holds its lock"; return 1; }
    note place "$(stat -c %i "$PLACE/backup" 2>/dev/null)" || return 1
    mkdir -m 700 "$PLACE/.uso-dead-park" && { [[ ! -e $PLACE/backup ]] || mv "$PLACE/backup" "$PLACE/.uso-dead-park/backup"; } || return 1
    note vm "$(stat -c %i "$VMDIR/.uso-backup" 2>/dev/null)" || return 1
    mkdir -m 700 "$VMDIR/.uso-dead-park" && { [[ ! -e $VMDIR/.uso-backup ]] || mv "$VMDIR/.uso-backup" "$VMDIR/.uso-dead-park/.uso-backup"; } || return 1

    [[ $LEG != s3 ]] || bucket "$key" "$sec" || return 1

    say "the set and the test's own Kopia"
    mkdir -p "$ROOT/snapshots" "$ROOT/btrfs-snap" "$ROOT/targets" "$W/plain" "$POOL/appdata/$KOPIA/cache" || return 1
    make_vm || return 1                                 # before the databases run: both at once may be too much for this server's memory
    make_set "$dpw" || return 1
    [[ $LEG == usb-kopia ]] && see=(-v "$ROOT/targets:/uso-targets:rw,slave")
    [[ $LEG == usb-files ]] && see=(-v "$W/plain:/repo")
    docker run -d --name "$KOPIA" --hostname kopia --network bridge --label net.unraid.docker.icon=/plugins/dynamix.docker.manager/images/question.png \
        -e PUID=0 -e PGID=0 -e UMASK=022 -e KOPIA_PERSIST_CREDENTIALS_ON_CONNECT=true --env-file <(printf 'USERNAME=uso-dead\nPASSWORD=%s\n' "$dpw") \
        -v "/mnt/user/appdata/$KOPIA:/config" -v "/mnt/user/appdata/$KOPIA/cache:/cache" -v "$ROOT/snapshots:/uso:ro,slave" ${see[@]+"${see[@]}"} "$KIMG" >/dev/null || return 1
    until_ok 60 docker exec "$KOPIA" kopia --version || return 1
    if [[ $LEG == s3 ]]; then
        kopia_secret "$rpw" "$key" "$sec" repository create s3 --bucket="$BUCKET" --prefix=repo/ --endpoint="$ip:9010" --disable-tls \
            --override-username=root --override-hostname=kopia >"$W/repo.out" 2>&1 || { say "no repository made: $(tail -2 "$W/repo.out" | tr '\n' ' ')"; return 1; }
        docker restart -t 10 "$KOPIA" >/dev/null
        until_ok 90 docker exec "$KOPIA" kopia repository status --json || { say "Kopia is not connected after its restart"; return 1; }
    else
        disk "$rpw" || return 1
    fi

    foreign_look "before the setup"
    say "the setup: only the set is on"
    local ub=$W/data/unraid-backup
    engine setup.sh --plan > "$W/plan.out" 2>&1 || { say "the plan failed: $(tail -3 "$W/plan.out" | tr '\n' ' ')"; return 1; }
    decisions "$(others)" < "$ub/state/setup-plan.json" > "$W/decisions.json" || return 1
    engine setup.sh --apply="$W/decisions.json" > "$W/apply.out" 2>&1; i=$?
    [[ $i == 0 && $(jq -r .result "$ub/state/setup-status.json") == ok ]] \
        || { say "the setup failed ($i): $(jq -r '[.messages[] | select(.level != "ok" and .level != "hint") | .text] | join("; ")' "$ub/state/setup-status.json" 2>/dev/null | cut -c1-600)"; return 1; }
    [[ $(grep -c '^kopia = yes' "$ub/settings.ini") == $(($(set_own | wc -w) + $(set_vms | wc -w))) && $(grep -c '^mode = kopia' "$ub/settings.ini") == $((SHAPE ? 2 + $(set_share | wc -w) : 1)) ]] || { say "settings.ini is not what was decided"; return 1; }

    say "the backup run"
    foreign_look "before the backup"
    engine backup.sh > "$W/run.out" 2>&1; i=$?
    foreign_look "after the backup"
    say "ended with $i, $(jq -r '"\(.result) \(.message // "")"' "$ub/state/status.json")"
    claim || return 1
    case $(jq -r .result "$ub/state/status.json") in ok|warnings) return 0 ;; esac
    return 1
}
# ---------------------------------------------------------------------------------------------------------- the set
# shape  -> the user's rule that keeps the dumps of $NODUMP at home, as people write it; the last leaves out its whole package.
# Relative to the app's own source: /<share>/<folder>/… The third has the pool's name in it: since engine 2.87.2 that is a folder of that
# name, never the pool - it keeps nothing at home, and the run must have said so (expect() below: said, instead of away)
shape() {
    case $SHAPE in
        1) echo '**/db/' ;;
        2) echo "/UnraidSecretaryOffice/backup/apps/$NODUMP/db/" ;;
        3) echo "/UnraidSecretaryOffice/cache/backup/apps/$NODUMP/db/" ;;
        4) echo '/UnraidSecretaryOffice/**/apps/' ;;
    esac
}
# others  -> the folders in appdata that aren't the test's, as rules of the share, one a line: nothing of this server goes offsite
others() { ls -A /mnt/user/appdata | grep -v '^uso-dead' | sed 's|.*|/&/|'; }
field() {           # <Name> <Target> <Type> <value> [<Mode>] [<Mask>]: one line of a template
    printf '  <Config Name="%s" Target="%s" Default="" Mode="%s" Description="" Type="%s" Display="always" Required="true" Mask="%s">%s</Config>\n' "$1" "$2" "${5:-}" "$3" "${6:-false}" "$4"
}
template() {        # <app> <password>  -> its template, as Unraid's «Add Container» writes it; nothing in it needs escaping
    local a=$1 img post='' f
    case $a in
        "$WEB") img=$AIMG post='nc -lk -p 8080 -e sh /www/page.sh'; f=$(field Page 8080 Port $WEBPORT tcp; field Files /www Path "/mnt/user/appdata/$a/www" rw) ;;
        "$OFF") img=$AIMG post='sleep 1000000'; f=$(field Files /data Path "/mnt/user/appdata/$a" rw) ;;
        "$DB") img=$DIMG post='--innodb-buffer-pool-size=16M --performance-schema=OFF'
            f=$(field Data /var/lib/mysql Path "/mnt/user/appdata/$a/data" rw; field MARIADB_ROOT_PASSWORD MARIADB_ROOT_PASSWORD Variable "$2" '' true; field MARIADB_DATABASE MARIADB_DATABASE Variable dead) ;;
        "$PG"|"$NODUMP") img=$PIMG post='postgres -c shared_buffers=16MB'
            f=$(field Data /var/lib/postgresql/data Path "/mnt/user/appdata/$a/data" rw; field POSTGRES_PASSWORD POSTGRES_PASSWORD Variable "$2" '' true; field POSTGRES_DB POSTGRES_DB Variable dead) ;;
        *) return 1 ;;
    esac
    cat << EOF
<?xml version="1.0"?>
<Container version="2">
  <Name>$a</Name>
  <Repository>$img</Repository>
  <Registry/>
  <Network>bridge</Network>
  <MyIP/>
  <Shell>sh</Shell>
  <Privileged>false</Privileged>
  <Support/>
  <Project/>
  <Overview>An app of the release test «server dead».</Overview>
  <Category>Tools:</Category>
  <WebUI/>
  <TemplateURL/>
  <Icon>/plugins/dynamix.docker.manager/images/question.png</Icon>
  <ExtraParams/>
  <PostArgs>$post</PostArgs>
  <CPUset/>
  <DateInstalled>$(date +%s)</DateInstalled>
  <DonateText/>
  <DonateLink/>
  <Requires/>
$f
</Container>
EOF
}
# the test's own share: with a file at its top, difficult names and an empty folder
set_share() { if ((SHAPE)) && [[ $LEG == usb-files ]]; then echo "$XSHARE"; fi; }
make_share() {
    local d=$POOL/$XSHARE
    [[ -n $(set_share) ]] || return 0
    note share "$XSHARE" && share_unraid share_make "$XSHARE" only cache >&2 && [[ -d $d ]] || return 1
    mkdir -p "$d/Fotos & Videos/Ägypten (2019)" "$d/leer" && echo 'uso-dead-beacon' > "$d/BEACON-share.txt" && head -c 200000 /dev/urandom > "$d/Fotos & Videos/Ägypten (2019)/Bild 1.jpg" || return 1
    chown -R 99:100 "$d/Fotos & Videos" "$d/leer" "$d/BEACON-share.txt" && chmod 640 "$d/BEACON-share.txt"
}
# a program that answers every request with a file's first line, run by nc for each
page_sh() { printf '%s\n' '#!/bin/sh' 'while IFS= read -r l; do [ "${#l}" -le 1 ] && break; done' "printf 'HTTP/1.0 200 OK\\r\\nContent-Type: text/plain\\r\\nConnection: close\\r\\n\\r\\n'" "$1"; }
files_set() {       # what lies in the apps' folders before they start. BEACON: must be found offsite. CANARY: must not
    local d=$POOL/appdata
    mkdir -p "$d/$DB/data" || return 1
    ((SHAPE)) || return 0
    mkdir -p "$d/$WEB/www/Bilder für Oma" "$d/$DB/notes" "$d/$DB/cache" "$d/$PG/data" "$d/$PG/notes/leer" "$d/$NODUMP/data" "$d/$OFF" "$d/$STACK/data" "$LOCAL" || return 1
    openssl rand -hex 16 > "$d/$WEB/www/index.html"; page_sh 'cat /www/index.html' > "$d/$WEB/www/page.sh"
    echo 'uso-dead-beacon' > "$d/$WEB/www/BEACON-web.txt"; head -c 300000 /dev/urandom > "$d/$WEB/www/Bilder für Oma/Ärger & Co (1).jpg"
    chown -R 99:100 "$d/$WEB"; chmod 640 "$d/$WEB/www/BEACON-web.txt"
    echo 'uso-dead-beacon' > "$d/$DB/notes/BEACON-db.txt"; chown 1000:1000 "$d/$DB/notes/BEACON-db.txt"; echo 'uso-dead-canary' > "$d/$DB/cache/CANARY-cache.txt"
    echo 'uso-dead-beacon' > "$d/$PG/notes/BEACON-pg.txt"; chmod 600 "$d/$PG/notes/BEACON-pg.txt"
    echo 'uso-dead-canary' > "$d/$OFF/CANARY-off.txt"; echo 'uso-dead-canary' > "$LOCAL/CANARY-local.txt"
    # the stack: front asks back over the network and adds a word that only .env has
    openssl rand -hex 16 > "$d/$STACK/data/word.txt"; echo 'uso-dead-beacon' > "$d/$STACK/data/BEACON-stack.txt"
    page_sh 'cat /srv/word.txt' > "$d/$STACK/data/back.sh"; page_sh 'echo "$DEAD_TOKEN $(wget -q -T 5 -O - http://back:8080/)"' > "$d/$STACK/data/front.sh"
    printf 'DEAD_TOKEN=%s\n' "$(openssl rand -hex 16)" > "$d/$STACK/.env"; chmod 600 "$d/$STACK/.env"
    jq -n --arg d "/mnt/user/appdata/$STACK/data" --arg i "$AIMG" --arg f "$FRONT" --arg b "$BACK" --arg n "$LAN" --arg p "$STACKPORT:8080" '
        def nc($s): ["nc", "-lk", "-p", "8080", "-e", "sh", "/srv/\($s).sh"];
        {services: {front: {image: $i, container_name: $f, command: nc("front"), environment: {DEAD_TOKEN: "${DEAD_TOKEN}"}, ports: [$p], volumes: ["\($d):/srv:ro"], networks: ["lan"], depends_on: ["back"]},
                    back: {image: $i, container_name: $b, command: nc("back"), volumes: ["\($d):/srv:ro"], networks: ["lan"]}}, networks: {lan: {name: $n}}}' > "$d/$STACK/compose.yaml"
}
fill() {            # <app>: its known rows. v = the sha256 of the row's number, so the Mac knows every checksum without being told
    local a=$1 b n i
    for b in $(probe_bases "$a"); do
        [[ $b == more ]] && { ((SHAPE)) || continue; }
        n=$(rows_of "$a" "$b")
        case $(probe_kind "$a") in
            mariadb) { echo "create database if not exists $b; use $b; create table t (id int primary key, v varchar(64));"; for ((i = 1; i <= n; i++)); do echo "insert into t values ($i, sha2($i, 256));"; done; } \
                | docker exec -i "$a" sh -c 'MYSQL_PWD=$MARIADB_ROOT_PASSWORD exec mariadb -h127.0.0.1 -uroot' || return 1 ;;
            postgres) echo "create table t (id int primary key, v text); insert into t select i, encode(sha256(i::text::bytea), 'hex') from generate_series(1, $n) i;" \
                | docker exec -i "$a" sh -c 'PGPASSWORD=$POSTGRES_PASSWORD exec psql -X -q -v ON_ERROR_STOP=1 -h 127.0.0.1 -U postgres -d "$1"' sh "$b" >/dev/null || return 1 ;;
        esac
    done
}
rows_of() { case $1/$2 in "$DB/dead") echo 1000 ;; "$DB/more") echo 200 ;; "$PG/dead") echo 500 ;; "$NODUMP/dead") echo 300 ;; esac; }
make_set() {        # <password>: each app from its own template by Unraid's own code, then looked at: what doesn't run here proves nothing there
    local a k r i
    files_set || { say "the apps' files were not made"; return 1; }
    make_share || { say "the share $XSHARE was not made"; return 1; }
    note tpl "$TPL" || return 1
    ((SHAPE)) && { note image "$PIMG" && docker tag "$PSRC" "$PIMG" || return 1; }
    for a in $(set_apps); do
        template "$a" "$1" > "$TPL/my-$a.xml" && sync -f "$TPL" && probe_make "$a" || { say "Unraid made no container from my-$a.xml"; return 1; }
    done
    for a in $(set_apps); do
        k=$(probe_kind "$a")
        case $k in mariadb|postgres) until_ok 120 probe_ready "$a" "$k" && fill "$a" || { say "$a: no database, or it was not filled"; return 1; } ;; esac
    done
    ((SHAPE)) || return 0
    r=$(stack_up "/mnt/user/appdata/$STACK") || { say "the stack: $r"; return 1; }
    say "the stack came up by: $r"
    until_ok 30 web_ok "$WEB" && until_ok 30 web_ok "$STACK" || { say "a page does not answer as it should: $(probe_page $WEBPORT | cut -c1-8)… / $(probe_page $STACKPORT | cut -c1-8)…"; return 1; }
}
make_vm() {
    ((SHAPE)) || return 0
    bash "$VMSH" ready 2>/dev/null || { say "no disk for $VMX was built (dead-vm.sh fetch, build): VMs are only offered"; return 0; }
    say "the VM $VMX, with its three values"
    note vmx "$VMX" && bash "$VMSH" make > "$VMX_EXPECT.part" && mv "$VMX_EXPECT.part" "$VMX_EXPECT"
}
page_of() { case $1 in "$WEB") head -1 "$POOL/appdata/$WEB/www/index.html" ;; "$STACK") echo "$(sed -n 's/^DEAD_TOKEN=//p' "$POOL/appdata/$STACK/.env") $(head -1 "$POOL/appdata/$STACK/data/word.txt")" ;; esac; }
web_ok() { local w; w=$(page_of "$1"); [[ ${#w} -ge 32 && $(probe_page "$([[ $1 == "$WEB" ]] && echo $WEBPORT || echo $STACKPORT)") == "$w" ]]; }

# what must be true on the new server. Goes to the Mac with the claim, never to the new server
expect() {
    local a k d b via
    ((SHAPE)) || return 0
    for a in "$WEB" "$DB" "$PG" "$NODUMP" "$STACK"; do
        k=$(probe_kind "$a"); d=$(probe_files_of "$a"); via=share; [[ " $(set_own) " == *" $a "* ]] && via=own
        jq -n --arg u "app:$a" --arg k "$k" --arg via "$via" --arg page "$(page_of "$a")" --argjson bases "$(for b in $(probe_bases "$a"); do jq -n --arg b "$b" --argjson n "$(rows_of "$a" "$b")" '{($b): $n}'; done | jq -s 'add // {}')" \
            --rawfile files <([[ -n $d ]] && probe_files "$POOL/appdata/$a/$d") --rawfile config <(probe_config "$a") \
            '{($u): ({kind: $k, via: $via, bases: $bases, files: ($files | split("\n") | map(select(. != ""))), config: ($config | split("\n") | map(select(. != "")))} + if $page != "" then {page: $page} else {} end)}'
    done | { cat; [[ -s $VMX_EXPECT ]] && jq --arg u "vm:$VMX" '{($u): .}' "$VMX_EXPECT"
        [[ -n $(set_share) ]] && jq -n --arg u "share:$XSHARE" --rawfile files <(probe_files "$POOL/$XSHARE") '{($u): {kind: "share", via: "own", files: ($files | split("\n") | map(select(. != "")))}}'; true; } | jq -s --argjson shape "$SHAPE" --arg rule "$(shape)" --arg nd "$NODUMP" --arg kp "$KOPIA" --arg off "$OFF" --arg vm "$VM" --arg xs "$(set_share)" '{shape: $shape, rule: $rule, units: (add | .["app:\($nd)"].dump = (if $shape == 3 then "free" else "away" end) | if $shape == 4 then .["app:\($nd)"].package = "away" else . end),
        beacons: (["BEACON-web.txt", "BEACON-db.txt", "BEACON-pg.txt", "BEACON-stack.txt", "\($vm)/vdisk1.img", "server/run.json"] + (if $xs != "" then ["BEACON-share.txt"] else [] end)),
        away: [{what: "the folder of the app that is switched off", path: "(^|/)(CANARY-off\\.txt|\($off)(/|$))"}, {what: "a folder of a share that is only backed up locally", path: "(^|/)CANARY-local\\.txt$"},
               {what: "the cache the user leaves out of an app", path: "(^|/)CANARY-cache\\.txt$"}, {what: "the folder of the Kopia that backs up, with its keys", path: "(^|/)(\($kp)/(cache|repository\\.config)|repository\\.config)"},
               (if $shape == 3 then empty else {what: "the dumps the user keeps at home", path: (if $shape == 4 then "(^|/)backup/apps/\($nd)/." else "(^|/)backup/apps/\($nd)/db/." end)} end)],
        said: (if $shape == 3 then [{code: "rule_names_base", name: $nd, rule: $rule}] else [] end),
        second: {what: "another copy of those dumps, inside the app'"'"'s own folder", path: "(^|/)\($nd)/\\.uso-backup/db/."}}'
}
# the plan's proposals → what is decided: the set, the VM and the place, nothing else
decisions() {       # <rules for appdata: the folders that aren't the test's, one a line>
    jq --arg vms "$(set_vms)" --arg k "$KOPIA" --arg root "$ROOT" --arg off "$OFF" --arg db "$DB" --arg nd "$NODUMP" --argjson shape "$SHAPE" --arg rule "$(shape)" --arg others "${1:-}" \
       --arg apps "$(set_apps)" --arg own "$(set_own)" --arg stack "$FRONT $BACK" --arg xs "$(set_share)" --arg leg "$LEG" '
        ($apps | split(" ")) as $apps | ($own | split(" ")) as $own | (if $shape > 0 then $stack | split(" ") else [] end) as $stack | ($apps - [$off]) as $on
        | ($vms | split(" ")) as $mine | ([.containers[].name] - $on - $stack - [$k]) as $skip | ([.vms[].name] - $mine) as $vms
        | .P | with_entries(select(.key | test("^(dump|nextcloud|app|partner)\\||\\|(partner|partner_place)$") | not))
        | with_entries(if (.key | test("^share\\|.*\\|mode$")) then .value = "off" else . end)
        | reduce $vms[] as $v (.; .["vm|\($v)|mode"] = "off" | .["vm|\($v)|prepare"] = "none")
        | . + {"share|appdata|mode": (if $shape > 0 then "kopia" else "snapshot" end), "share|domains|mode": "snapshot", "share|UnraidSecretaryOffice|mode": "kopia",
               "share|UnraidSecretaryOffice|kopia_ignore": ["/.uso-base-aside/", "/.uso-dead-park/", "/restore/"],
               "general|snap_prefix": "uso-dead-", "general|mount_root": "\($root)/snapshots", "general|view_root": "\($root)/btrfs-snap",
               "general|dumps_share": "UnraidSecretaryOffice", "general|keep_mounts": "no",
               "docker|stop": "none", "docker|skip": $skip, "docker|no_stop": [], "docker|known": ($skip + $on + $stack + [$k] | unique),
               "flash|mode": "off", "libvirt|mode": "off",
               "kopia|enabled": (if $leg == "s3" then "yes" else "no" end), "kopia|container": $k, "kopia|identity": "root@kopia"}
        | if $xs != "" then .["share|\($xs)|mode"] = "kopia" else . end
        | reduce $mine[] as $v (.; .["vm|\($v)|mode"] = "snapshot" | .["vm|\($v)|prepare"] = "none" | .["vm|\($v)|kopia"] = "yes" | .["vm|\($v)|folder"] = ["domains/\($v)"])
        | reduce $own[] as $a (.; .["app|\($a)|kopia"] = "yes" | .["app|\($a)|folder"] = ["appdata/\($a)"])
        | reduce ($on[] | select(test("-(db|pg|nodump)$"))) as $a (.; .["dump|\($a)|type"] = (if $a == $db then "mariadb" else "postgres" end))
        | if $shape > 0 then .["share|appdata|kopia_ignore"] = (($others | split("\n") | map(select(. != ""))) + ["/\($off)/", "/\($k)/"])
            | .["app|\($db)|kopia_ignore"] = ["/appdata/\($db)/cache/"] | .["app|\($nd)|kopia_ignore"] = [$rule] else . end'
}

# the claim: what the old office says is safe - the run's results, its settings, and Mr. Restori's own look with the same tree
claim() {
    local c=$W/claim s=$W/data/unraid-backup
    cp "$s/state/results.json" "$s/state/status.json" "$s/settings.ini" "$c/" || return 1
    mkdir -p "$W/run"
    scan "$W/tree" "$W/data" "$W/run" > "$c/restore.json" 2> "$c/scan.err" || { say "Mr. Restori's look failed: $(head -c 300 "$c/scan.err")"; return 1; }
    if [[ $LEG == s3 ]]; then claim_s3 "$c"; else claim_disk "$c" "$s/state"; fi || return 1
    (cd "$PLACE/backup" && find . -maxdepth 3 -printf '%P\n' | sort) > "$c/place.txt"
    ((SHAPE == 0)) || expect > "$c/expect.json" || { say "what is expected was not written down"; return 1; }
}
claim_s3() {
    docker exec "$KOPIA" kopia --no-progress snapshot list --all --json 2>/dev/null \
        | jq '[.[] | {source: "\(.source.userName)@\(.source.host):\(.source.path)", id: .id, time: .startTime, files: .rootEntry.summ.files}]' > "$1/sources.json" || return 1
    docker exec "$KOPIA" kopia --no-progress policy show root@kopia:/uso/UnraidSecretaryOffice --json 2>/dev/null | jq '{ignore: .files.ignore}' > "$1/place-policy.json"
    return 0
}
# what the run itself says it brought to the disk. A repository: the run's list of what was copied. Plain files: the target's own record of each unit
claim_disk() {      # <claim> <the engine's state folder>
    local id; id=$(cat "$W/target") || return 1
    mkdir -p "$1/target" && cp "$2/target-$id/"*.json "$1/target/" || { say "the run left no record of the target"; return 1; }
    if [[ $LEG == usb-kopia ]]; then jq --arg id "$id" '{mode: "kopia", done: [.targets[] | select(.id == $id) | .done[] | {name, ok: (.ok == true)}]}' "$2/status.json"
    else jq '{mode: "files", done: [.units[] | {name: (if .kind == "app" or .kind == "vm" then "\(.kind):\(.name)" else .name end), ok: (.last.result == "ok")}]}' "$1/target/states.json"; fi > "$1/target.json" \
        || { say "what went to the disk can't be told"; return 1; }
}
scan() {            # <tree> <data folder> <run folder> → the desk's state, by the desk's own code, without an agent
    OFFICE_DATA_DIR=$2 OFFICE_RUN_DIR=$3 OFFICE_TMP_DIR=$3 php -d date.timezone="$(sed -n 's/^timeZone="\(.*\)"/\1/p' /var/local/emhttp/var.ini)" -d display_errors=stderr -r '
        define("AGENT_LIBRARY_ONLY", 1); define("OFFICE_WEB", $argv[1] . "/public"); require $argv[1] . "/agent/agent.php";
        echo json_encode(rsScan(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);' "$1" 7>&- 8>&-
}

# a folder of the test's, by its exact name; never with something mounted below it
gone() {
    case ${1:?} in
        "$POOL/appdata/$WEB"|"$POOL/appdata/$DB"|"$POOL/appdata/$PG"|"$POOL/appdata/$NODUMP"|"$POOL/appdata/$OFF"|"$POOL/appdata/$STACK"|"$POOL/appdata/$KOPIA"|"$LOCAL"|"$W"|"$ROOT") ;;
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
share_gone() {      # the test's own share, by its exact name: emptied, then Unraid's «Delete»
    local d=$POOL/$XSHARE
    [[ $XSHARE == uso-dead-share ]] || return 1
    [[ -e $d || -e /boot/config/shares/$XSHARE.cfg ]] || return 0
    grep -qF " $d/" /proc/mounts && { say "something is still mounted below $d"; return 1; }
    [[ ! -d $d ]] || find "${d:?}" -xdev -mindepth 1 -delete || return 1
    share_unraid share_remove "$XSHARE" && [[ ! -e $d && ! -e /boot/config/shares/$XSHARE.cfg ]] || { say "the share $XSHARE was not removed"; return 1; }
}
undo() {
    local rc=0 p s m f
    [[ -d $JN ]] || { say "no journal: nothing to undo here"; return 0; }
    if noted open; then
        p=$(ps -eo pid=,args= | awk -v w="$W/tree/backup/" 'index($0, w) && !/awk/ { print $1 }')
        [[ -n $p ]] && { say "the test's run is ended"; kill -TERM $p 2>/dev/null; for ((s = 0; s < 90; s++)); do kill -0 $p 2>/dev/null || break; sleep 1; done; }
        [[ -f $W/tree/backup/backup.sh && -f $W/data/unraid-backup/settings.ini ]] && engine backup.sh --unmount >/dev/null 2>&1
        docker rm -f "${EVERY[@]}" "$KOPIA" >/dev/null 2>&1
        stack_down || rc=1
        noted vmx && { bash "$VMSH" undo || rc=1; }
        noted tpl && { for f in "${EVERY[@]}"; do rm -f "$TPL/my-$f.xml" || rc=1; done; sync -f "$TPL" || rc=1; }
        noted image && docker image inspect "$PIMG" >/dev/null 2>&1 && { docker image inspect "$PSRC" >/dev/null 2>&1 && docker image rm "$PIMG" >/dev/null || rc=1; }      # only the second name goes
        while read -r m; do umount "$m" 2>/dev/null || { sleep 2; umount "$m" || rc=1; }; done < <(awk -v a="$ROOT/" -v b="$STAGE" 'index($2, a) == 1 || $2 == b { print $2 }' /proc/mounts | sort -r)
        rmdir "$STAGE" 2>/dev/null
        while read -r s; do zfs destroy "$s" 2>/dev/null || { sleep 3; zfs destroy "$s" || rc=1; }; done < <(snaps)
        noted share && { share_gone || rc=1; }
        user_script_gone || rc=1
        put_back place "$PLACE" backup || rc=1
        put_back vm "$VMDIR" .uso-backup || rc=1
        for p in "$LOCAL" "${EVERY[@]/#/$POOL/appdata/}" "$POOL/appdata/$STACK" "$POOL/appdata/$KOPIA" "$ROOT" "$W"; do [[ ! -e $p ]] || gone "$p" || rc=1; done
        ((rc == 0)) || { say "not all undone: the journal stays, call undo again"; return 3; }
        looks > /tmp/uso-dead-looks.after
        if ! diff "$JN/looks.before" /tmp/uso-dead-looks.after > /tmp/uso-dead-looks.diff; then say "NOT AS BEFORE:"; head -20 /tmp/uso-dead-looks.diff; rc=3; fi
        rm -f /tmp/uso-dead-looks.after; ((rc == 0)) && rm -f /tmp/uso-dead-looks.diff
        noted agent && (cd / && env -u XDG_RUNTIME_DIR -u SSH_CLIENT -u SSH_CONNECTION -u SSH_TTY -u SSH_AUTH_SOCK setsid bash /usr/local/emhttp/plugins/$PL/scripts/agent.sh start </dev/null >/dev/null 2>&1)
        ((rc == 0)) || { say "the office runs again; the journal stays in $JN for a look"; return 3; }
    fi
    for f in place vm vmx agent target tpl image share looks.before open; do rm -f "${JN:?}/$f"; done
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
    run) SHAPE=${4:-0}; [[ $SHAPE == [0-4] ]] || { say "a shape from 1 to 4"; exit 2; }; run "${2:?address}" "${3:?tree}" ;;
    self) SHAPE=${2:?}; "${@:3}" ;;                     # the self-test: one function
    undo) undo ;;
    undo-target) undo_target ;;
    foreign) foreign ;;
    *) echo "dead-old.sh check <address> | run <address> <tree> [<shape>] | undo | undo-target | foreign" >&2; exit 2 ;;
esac
