#!/bin/bash
# What base.sh --prune removes: of each kind of aside base.sh made all but the newest 3. Sourced by base.sh (its act,
# warn and fails); the folders are handed over, so tests/run.php runs the real thing in an invented tree.
# A name is never split at blanks, and a folder goes only when its path is exactly what base.sh itself makes:
#   <data folder>.aside-<stamp>[-<profile>]   <base>.aside-<stamp>   <pool, disk or share>/.uso-base-aside/<stamp>
#   <flash folder>/<stamp>                    <dataset>@uso-aside-<stamp>-<the old name>
# Anything else is left where it is and said, and the prune ends with 1. (2026-12-08: the share «Fotos Ärger» split at
# its blank - the dry run would have removed /mnt/disk1/Fotos, another share.)
ASIDE_STAMP='[0-9]{8}-[0-9]{6}'

# aside_ok <path> <start, all but the stamp> [profile]: the path is <start><stamp>, with «profile» also <start><stamp>-<profile>;
# a real folder, and no link on the way that base.sh made itself
aside_ok() {
    local path=$1 start=$2 end=${1:${#2}}
    [[ $start == /?*/?* && "$start/" != */../* && ${path:0:${#start}} == "$start" ]] || return 1
    [[ $end =~ ^$ASIDE_STAMP$ || ( ${3:-} == profile && $end =~ ^$ASIDE_STAMP-[a-z][a-z0-9-]*$ ) ]] || return 1
    [[ -d $path && ! -L $path && ! -L ${start%/} ]]
}

# aside_rm <path> <start> [profile]: the one place that removes one
aside_rm() {
    local v
    aside_ok "$@" || { echo "base: ! refused - $1 is no aside of base.sh's, left alone" >&2; return 1; }
    # a pool's own: the engine's btrfs snapshots (read-only subvolumes - rm can't take them)
    for v in "$1"/btrfs-snap/*; do [[ -d $v && ! -L $v ]] && btrfs subvolume delete "$v" >/dev/null; done
    rm -rf -- "$1"
}

# asides_old <what> <start> [profile]: of the folders <start>… the newest 3 stay
asides_old() {
    local what=$1 start=$2 x i
    local -a ok=()
    for x in "$start"*; do        # in the order of their stamps
        [[ -e $x || -L $x ]] || continue
        if aside_ok "$x" "${@:2}"; then ok+=("$x")
        else warn "refused - $x is no aside of base.sh's, left alone"; fails=$((fails + 1)); fi
    done
    for ((i = 0; i < ${#ok[@]} - 3; i++)); do act "remove the old $what ${ok[i]}" aside_rm "${ok[i]}" "${@:2}"; done
}

# asides_prune <data folder> <base> <flash folder> <root of a pool or disk>…
asides_prune() {
    local d=$1 db=$2 flash=$3 r s x n=0 last=''
    local -a snaps=()
    shift 3
    asides_old 'data folder aside' "$d.aside-" profile
    asides_old 'base aside' "$db.aside-"
    for r in "$@"; do
        for s in "$r" "$r"/*; do
            [[ -d $s/.uso-base-aside && ! -L $s ]] && asides_old aside "$s/.uso-base-aside/"
        done
    done
    [[ -d $flash ]] && asides_old 'flash aside' "$flash/"
    command -v zfs >/dev/null || return 0
    # the snapshots of the newest 3 resets stay (a reset renames many: counted by stamp, over all datasets); only names of that form
    while IFS=$'\t' read -r x s; do
        [[ $x == "$last" ]] || { n=$((n + 1)); last=$x; }
        ((n > 3)) && snaps+=("$s")
    done < <(zfs list -H -t snapshot -o name 2>/dev/null | grep -v '/UnraidSecretaryOffice-partners' | sed -nE "s/^([^@]+@uso-aside-($ASIDE_STAMP)-.+)\$/\\2\\t\\1/p" | sort -r)
    for s in "${snaps[@]}"; do act "destroy the old snapshot aside $s" zfs destroy "$s"; done
}
