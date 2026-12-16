#!/bin/bash
# The hands of the person in the held room (README.md, «A room for a person»): what they would click on Unraid's own pages of
# the new server. Runs on that server, as root; sent there by dead.sh into /tmp/uso-dead-new, called by the «do» in the
# person's folder. Nothing here knows what is right: paths, names and the order come from the person.
#
#   dead-hands.sh shares | share-add <name> [<pool>|array] | docker on|off | apps | app-add <template> | app-start|app-stop|app-log <name>
#   dead-hands.sh templates | vms | vms on|off | install-office
#   dead-hands.sh install-kopia <container path>=<host path>[:ro] …
#   dead-hands.sh kopia-connect [--as <user@host>]      on stdin: address, bucket, folder, key, secret, repository password
#   dead-hands.sh kopia <arguments of kopia's own command line …>
#   dead-hands.sh terminal <command>
# Exit: what the thing done ended with; 2 refused.
set -u
PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin
readonly HERE=/tmp/uso-dead-new J=/boot/config/plugins/uso-dead PL=unraid-secretary-office
readonly TPL=/boot/config/plugins/dockerMan/templates-user
readonly KIMG=ghcr.io/imagegenius/kopia:latest
cd /root 2>/dev/null || cd / || exit 2

say() { printf '%s\n' "$*"; }
refuse() { say "NOT DONE: $*"; exit 2; }
until_ok() { local n=$1; shift; while ((n-- > 0)); do "$@" >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }
may() {             # against slips, not against will
    local c=$*
    # what is parked, the test's own things, whole disks, the server itself, other machines
    if [[ $c =~ (\.uso-dead|uso-dead-park|uso-dead-new|plugins/uso-dead|uso-dead-tools) ]]; then refuse "that belongs to the test, not to your server"; fi
    if [[ $c =~ (^|[^A-Za-z0-9_./-])(init|nft|ssh|scp|sftp|rclone|killall|pkill)([^A-Za-z0-9_-]|$) || $c =~ (^|[^A-Za-z0-9_.-])(reboot|poweroff|powerdown|shutdown|halt|telinit|wipefs|sgdisk|fdisk|parted|zpool|mdcmd|iptables)([^A-Za-z0-9_-]|$) || $c =~ mkfs|cmdStop|cmdStart|/dev/(sd|nvme|md|vd) ]]; then refuse "not in this room (the server itself, its raw disks, other machines)"; fi
    if [[ $c =~ (^|[^A-Za-z0-9_-])find[[:space:]] && $c =~ -delete|-exec ]]; then refuse "look with find, then name the folder you mean"; fi
    if [[ $c =~ (^|[^A-Za-z0-9_-])(rm|mv|chmod|chown|rsync)[[:space:]].*(/mnt(/(user0?|cache|disk[0-9]+))?/?|/boot(/config(/plugins)?)?/?|[[:space:]]/)(\*|\.\*)?([[:space:]\;\&\|]|$) ]]; then refuse "that would work on a whole disk or on everything: name the folder you mean"; fi
}
[[ ${1:-} == may ]] && { shift; may "$@"; exit 0; }           # the self-test asks what the terminal would refuse
[[ -f $J/entered.mark && ! -f $J/home.mark && ! -f $J/closing.mark ]] || refuse "the room is closed, the time is over"
docker_there() { timeout 20 docker info >/dev/null 2>&1 || refuse "Docker is off"; }
name_ok() { [[ $1 =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || refuse "«$1» is no name"; }
cfg() { local f=$1; grep -q "^$2=" "$f" || refuse "no $2 in $f"; sed "s/^$2=\"[^\"]*\"/$2=\"$3\"/" "$f" > "$f.uso-dead-tmp" && mv "$f.uso-dead-tmp" "$f" && emcmd cmdStatus=Apply; }

shares() {
    awk -F'"' '/^\["/ { n = $2 } /^useCache=/ { u = $2 } /^cachePool=/ { p = $2 } /^exclusive=/ { if (n != "") printf "%-28s %s\n", n, (u == "only" ? "on the pool " p : (u == "no" ? "on the array" : "pool " p " and array")); n = "" }' /var/local/emhttp/shares.ini
}
share_add() {
    local n=${1:?a name} where=${2:-cache}
    name_ok "$n"
    [[ $where == array || -d /mnt/$where && $where =~ ^[a-z0-9_-]+$ ]] || refuse "there is no pool «$where» here (cache, or array)"
    ( SC_DIR=$HERE; KEEP_STASH=$HERE/stash; . "$HERE/states-common.sh"; . "$HERE/states-shares.sh"
      if [[ $where == array ]]; then share_make "$n" no; else share_make "$n" only "$where"; fi )
}
docker_sw() {
    case ${1:-} in
        on) cfg /boot/config/docker.cfg DOCKER_ENABLED yes && until_ok 180 docker info || refuse "Docker does not start"
            # no download in this room: what «Apps» would fetch is here already
            for f in "$HERE"/image-*.tar; do docker load -i "$f" >/dev/null || return 1; done
            say "Docker is on" ;;
        off) cfg /boot/config/docker.cfg DOCKER_ENABLED no && say "Docker goes off" ;;
        *) refuse "docker on, or docker off" ;;
    esac
}
vms() {
    case ${1:-} in
        on) cfg /boot/config/domain.cfg SERVICE enable && until_ok 120 pidof libvirtd || refuse "the VM service does not start"; say "the VM service is on" ;;
        off) cfg /boot/config/domain.cfg SERVICE disable && say "the VM service goes off" ;;
        '') pidof libvirtd >/dev/null || { say "the VM service is off (Settings → VM Manager)"; return 0; }
            for f in /etc/libvirt/qemu/*.xml; do [[ -f $f ]] && { f=${f##*/}; say "VM: ${f%.xml}"; }; done; return 0 ;;
        *) refuse "vms, vms on, or vms off" ;;
    esac
}
apps() { docker_there; docker ps -a --format 'table {{.Names}}\t{{.Image}}\t{{.Status}}'; }
app_add() {
    local n=${1:?a template}; name_ok "$n"; docker_there
    [[ -f $TPL/my-$n.xml ]] || refuse "there is no template «$n» under Docker → Add Container (do templates)"
    docker inspect "$n" >/dev/null 2>&1 && refuse "an app «$n» is there already"
    /usr/local/emhttp/plugins/dynamix.docker.manager/scripts/rebuild_container "$n" < /dev/null > "$HERE/add.out" 2>&1
    docker start "$n" >/dev/null 2>&1
    docker ps -a --filter "name=^/$n\$" --format '{{.Names}} {{.Status}}' | grep . || { say "Unraid made no container:"; sed 's/<[^>]*>/ /g' "$HERE/add.out" | tail -5 | cut -c1-400; return 1; }
}
install_kopia() {
    local a m=()
    docker_there
    docker inspect kopia >/dev/null 2>&1 && refuse "an app «kopia» is there already (do terminal 'docker rm -f kopia' takes it away)"
    (($#)) || refuse "which paths? <container path>=<host path>, a «:ro» behind it for read only"
    for a in "$@"; do
        [[ $a =~ ^(/[^=:]*)=(/mnt/[^=:]*)(:ro)?$ ]] || refuse "«$a» is no path: <container path>=<host path>, the host path below /mnt"
        [[ ${BASH_REMATCH[2]} != *uso-dead* && ${BASH_REMATCH[2]} != *..* ]] || refuse "not that folder"
        mkdir -p "${BASH_REMATCH[2]}" || return 1
        m+=(-v "${BASH_REMATCH[2]}:${BASH_REMATCH[1]}$([[ -n ${BASH_REMATCH[3]} ]] && echo ':ro,slave' || echo ':rw,slave')")
    done
    mkdir -p /mnt/user/appdata/kopia/cache || return 1
    docker run -d --name kopia --hostname kopia --network bridge --label net.unraid.docker.icon=/plugins/dynamix.docker.manager/images/question.png \
        -e PUID=0 -e PGID=0 -e UMASK=022 -e KOPIA_PERSIST_CREDENTIALS_ON_CONNECT=true --env-file <(printf 'USERNAME=owner\nPASSWORD=%s\n' "$(openssl rand -hex 16)") \
        -v /mnt/user/appdata/kopia:/config -v /mnt/user/appdata/kopia/cache:/cache "${m[@]}" "$KIMG" >/dev/null || return 1
    until_ok 60 docker exec kopia kopia --version && say "Kopia runs (its own settings lie in /mnt/user/appdata/kopia)"
}
kopia_there() { docker_there; [[ $(docker inspect -f '{{.State.Running}}' kopia 2>/dev/null) == true ]] || refuse "there is no running app «kopia»"; }
kopia_connect() {
    local ep b pre k s pw who=()
    IFS= read -r ep; IFS= read -r b; IFS= read -r pre; IFS= read -r k; IFS= read -r s; IFS= read -r pw
    [[ ${1:-} == --as && ${2:-} =~ ^[A-Za-z0-9._-]+@[A-Za-z0-9._-]+$ ]] && who=("--override-username=${2%@*}" "--override-hostname=${2#*@}")
    kopia_there
    printf '%s\n%s\n%s\n' "$pw" "$k" "$s" | timeout 180 docker exec -i kopia sh -c 'IFS= read -r KOPIA_PASSWORD; IFS= read -r AWS_ACCESS_KEY_ID; IFS= read -r AWS_SECRET_ACCESS_KEY
        export KOPIA_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; exec kopia --no-progress "$@"' sh repository connect s3 --bucket="$b" --prefix="$pre" --endpoint="$ep" --disable-tls "${who[@]}" 2>&1 | grep -v '^$' | cut -c1-300 | tail -12
    return "${PIPESTATUS[1]}"
}
install_office() {
    local tree=$HERE/tree v ver
    [[ -f /var/log/plugins/$PL.plg ]] && refuse "the office is installed already"
    v=$(sed -n "s/^const OFFICE_VERSION = '\([^']*\)'.*/\1/p" "$tree/src/bootstrap.php"); ver=$(date -u +%Y.%m.%d)z
    (cd "$tree" && bash plugin/build.sh "$v" "$ver") > "$HERE/build.out" 2>&1 || refuse "the package was not built: a fault of the test, not yours"
    mkdir -p "/boot/config/plugins/$PL" && cp "$tree/dist/$PL-$ver.txz" "/boot/config/plugins/$PL/" || return 1
    plugin install "$tree/dist/$PL.plg" forced > "$HERE/install.out" 2>&1 < /dev/null
    [[ -f /var/log/plugins/$PL.plg ]] || { say "it did not install:"; tail -5 "$HERE/install.out"; return 1; }
    say "the office is installed: «USO» is in Unraid's menu now"
}
terminal() {
    may "$@"
    timeout 900 bash -c "$*" < /dev/null 2>&1 | cut -c1-600 | head -300
    return "${PIPESTATUS[0]}"
}

cmd=${1:-}; shift
case $cmd in
    shares) shares ;;
    share-add) share_add "$@" ;;
    docker) docker_sw "$@" ;;
    vms) vms "$@" ;;
    apps) apps ;;
    templates) ls "$TPL" 2>/dev/null | sed -n 's/^my-\(.*\)\.xml$/\1/p' ;;
    app-add) app_add "$@" ;;
    app-start|app-stop) name_ok "${1:?an app}"; docker_there; docker "${cmd#app-}" "$1" ;;
    app-log) name_ok "${1:?an app}"; docker_there; docker logs --tail 60 "$1" 2>&1 | cut -c1-300 ;;
    install-kopia) install_kopia "$@" ;;
    kopia-connect) kopia_connect "$@" ;;
    kopia) kopia_there; timeout 1800 docker exec kopia kopia --no-progress "$@" < /dev/null 2>&1 | cut -c1-400 | head -300; exit "${PIPESTATUS[0]}" ;;
    install-office) install_office ;;
    terminal) terminal "$@" ;;
    *) refuse "unknown: $cmd" ;;
esac
