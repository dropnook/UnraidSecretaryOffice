#!/bin/bash
# The USB disk of the release test «server dead» (README.md, «Server dead», the legs with a disk), on either server: is it there,
# is it the right one, what lies on it. The office is not asked: what it says of the disk is checked against this. The disk is known
# by its serial number alone, which comes from the Mac's settings and is in no file of the repository.
#
#   dead-disk.sh wait <serial> there|gone <seconds>    until this server sees it, or sees it no more
#   dead-disk.sh guard <serial> <GB>    may it be formatted? Exactly one disk with this serial number, on USB, made by a virtual machine's
#                                       host (QEMU), about that big, in use by nobody. Says which device it is
#   dead-disk.sh list <serial>          everything on it, one entry a line (path, kind, rights, owner, size, time, link, sha256), the last
#                                       line «end <entries>». Mounted read-only for it, its journal not even replayed, and unmounted again
#   dead-disk.sh words <serial>         stdin: one set of words a line (<name><TAB><how><TAB><words>; how: plain | gz | secret): in how many files
#                                       on the disk they stand. gz: in the packed ones too; secret: also as Kopia writes a password down (base64)
#   dead-disk.sh names <serial> <image> the repository's password on stdin: every name in its snapshots (<source><TAB><path>), by a Kopia of
#                                       the test's own that sees the disk read-only and no network
#   dead-disk.sh close <serial>         nothing of it is mounted any more
#
# Exit: 0 yes or done, 1 no, 2 not the right disk, or the test could not go on.
set -u
PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin
readonly AT=/mnt/addons/uso-dead-disk                   # where this script looks at it: never below the office's own mount points
say() { printf '%s %s\n' "$(date +%T)" "$*"; }

# devs <serial>  -> the disks with exactly this serial number, one a line (sdx)
devs() { [[ $1 =~ ^[A-Za-z0-9._-]{4,64}$ ]] || return 1; lsblk -dnro NAME,TYPE,SERIAL 2>/dev/null | awk -v s="$1" '$2 == "disk" && $3 == s { print $1 }'; }
one() { local d; d=$(devs "$1"); [[ $d =~ ^[a-z]+$ ]] && echo "$d"; }
of() { cat "/sys/block/$1/$2" 2>/dev/null | sed 's/^ *//; s/ *$//'; }
# where it is mounted, the last mount first. A partition belongs to it by its name
mounts() { awk -v d="/dev/$1" 'index($1, d) == 1 && substr($1, length(d) + 1) ~ /^[0-9]*$/ { print $2 }' /proc/mounts | tac; }

wait_for() {        # <serial> there|gone <seconds>
    local i d
    for ((i = 0; i < $3; i++)); do
        d=$(devs "$1")
        [[ $2 == there && $d =~ ^[a-z]+$ ]] && return 0
        [[ $2 == gone && -z $d ]] && return 0
        sleep 1
    done
    say "after $3 s the disk is $([[ -n $d ]] && echo "still here ($(tr '\n' ' ' <<< "$d" | sed 's/ $//'))" || echo 'not here')"; return 1
}
guard() {           # <serial> <GB>: every «no» is said, and one is enough
    local d all no='' size
    all=$(devs "$1"); d=$(one "$1")
    [[ -n $all ]] || { say "NO: no disk with the serial number of the test's"; return 2; }
    [[ -n $d ]] || { say "NO: more than one disk has the serial number of the test's"; return 2; }
    [[ $(of "$d" device/vendor) == QEMU && $(of "$d" device/model) == QEMU* ]] || { say "NO: $d is no virtual disk ($(of "$d" device/vendor) $(of "$d" device/model))"; no=1; }
    [[ $(lsblk -dnro TRAN "/dev/$d" 2>/dev/null) == usb ]] || { say "NO: $d is not on USB"; no=1; }
    size=$(of "$d" size); size=$((${size:-0} * 512))
    [[ $2 =~ ^[1-9][0-9]{0,3}$ ]] && ((size >= $2 * 950000000 && size <= $2 * 1130000000)) || { say "NO: $d has $((size / 1000000000)) GB, not about $2"; no=1; }      # GB or GiB, as the person counted
    [[ -z $(mounts "$d") ]] || { say "NO: $d is mounted"; no=1; }
    [[ -z $(ls -A "/sys/block/$d/holders" 2>/dev/null) ]] || { say "NO: $d is held by another device"; no=1; }
    grep -qE "^device=\"$d\"" /var/local/emhttp/disks.ini 2>/dev/null && { say "NO: $d belongs to the array or a pool"; no=1; }
    [[ -z $no ]] || return 2
    say "the test's disk: $d, virtual, $((size / 1000000000)) GB, in use by nobody"
}
close() {           # <serial>
    local d m i
    d=$(one "$1") || { [[ -z $(devs "$1") ]] && return 0; return 1; }
    for ((i = 0; i < 20; i++)); do
        m=$(mounts "$d"); [[ -z $m ]] && { rmdir "$AT" 2>/dev/null; return 0; }
        while IFS= read -r m; do umount "$m" 2>/dev/null; done <<< "$m"
        sleep 1
    done
    say "still mounted: $(mounts "$d" | tr '\n' ' ')"; return 1
}
open_ro() {         # <serial>: its file system at $AT
    local d p; d=$(one "$1") || { say "the disk is not here"; return 2; }
    [[ -z $(mounts "$d") ]] || { say "the disk is mounted: the office still holds it"; return 2; }
    p=$(lsblk -nrpo NAME,FSTYPE "/dev/$d" 2>/dev/null | awk '$2 == "xfs" { print $1 }'); [[ $p =~ ^/dev/[a-z0-9]+$ ]] || { say "no file system of an office on the disk"; return 2; }
    mkdir -p "$AT" && mount -t xfs -o ro,norecovery,nosuid,nodev,noexec "$p" "$AT" || { say "the disk can't be looked at"; return 2; }
}
list() {
    local rc=0
    open_ro "$1" >&2 || return 2
    (cd "$AT" && find . -mindepth 1 -printf '%P\t%y\t%m\t%U:%G\t%s\t%T@\t%l\n' | LC_ALL=C sort | while IFS= read -r l; do
        IFS=$'\t' read -r p y _ <<< "$l"
        printf '%s\t%s\n' "$l" "$([[ $y == f ]] && sha256sum < "$p" | cut -d' ' -f1 || echo -)"
    done | awk '{ print } END { print "end\t" NR }') || rc=2
    close "$1" >&2 || return 2
    return $rc
}
words() {
    local name how w f n
    open_ro "$1" >&2 || return 2
    while IFS=$'\t' read -r name how w; do
        [[ ${#w} -ge 6 ]] || { close "$1" >&2; say "nothing to look for: $name" >&2; return 2; }
        # the words are never an argument of a process
        needles() { printf '%s\n' "$w"; [[ $how != secret ]] || printf '%s' "$w" | base64 -w 0 | sed 's/=*$//'; }
        n=$(grep -ralF -f <(needles) "$AT" 2>/dev/null | wc -l)
        [[ $how == plain ]] || while IFS= read -r -d '' f; do gzip -dcq "$f" 2>/dev/null | grep -qaF -f <(needles) && n=$((n + 1)); done < <(find "$AT" -type f -name '*.gz' -print0)
        printf '%s\t%s\n' "$name" "$((n))"
    done
    close "$1" >&2 || return 2
}
names() {           # <serial> <image>
    local pw rc=0 t=/tmp/uso-dead-look src id
    IFS= read -r pw
    k() { timeout 300 docker exec uso-dead-look kopia --config-file=/tmp/look.config --no-progress "$@" < /dev/null 2> $t.err; }
    open_ro "$1" >&2 || return 2
    [[ -d $AT/kopia ]] || { close "$1" >&2; say "no repository on the disk" >&2; return 2; }
    docker rm -f uso-dead-look >/dev/null 2>&1
    docker run -d --name uso-dead-look --network none --label net.unraid.docker.icon=/plugins/dynamix.docker.manager/images/question.png -v "$AT/kopia:/repo:ro" --entrypoint sleep "$2" 3600 >/dev/null 2> $t.err \
        && printf '%s\n' "$pw" | timeout 180 docker exec -i uso-dead-look sh -c 'IFS= read -r KOPIA_PASSWORD; export KOPIA_PASSWORD; exec kopia --config-file=/tmp/look.config --no-progress "$@"' sh \
            repository connect filesystem --path=/repo --readonly --persist-credentials --cache-directory=/tmp/look-cache >/dev/null 2> $t.err \
        && k snapshot list --all --json > $t.json || rc=2
    ((rc)) || while IFS=$'\t' read -r src id; do
        k ls -r "$id" | sed 's|/$||' | awk -v s="$src" '{ print s "\t" $0 }' || { rc=2; break; }
    done < <(jq -r '.[] | [.source.path, .id] | @tsv' $t.json)
    ((rc == 0)) || say "the repository was not read: $(tail -1 $t.err)" >&2
    docker rm -f uso-dead-look >/dev/null 2>&1; rm -f $t.err $t.json
    close "$1" >&2 || return 2
    return $rc
}

set -o pipefail
case ${1:-} in
    wait) [[ ${3:-} == there || ${3:-} == gone ]] && wait_for "$2" "$3" "${4:?seconds}" ;;
    guard) guard "${2:?serial}" "${3:?GB}" ;;
    list) list "${2:?serial}" ;;
    words) words "${2:?serial}" ;;
    names) names "${2:?serial}" "${3:?image}" ;;
    close) close "${2:?serial}" ;;
    *) echo "dead-disk.sh wait <serial> there|gone <seconds> | guard <serial> <GB> | list <serial> | words <serial> | names <serial> <image> | close <serial>" >&2; exit 2 ;;
esac
