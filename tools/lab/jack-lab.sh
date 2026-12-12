#!/bin/bash
# tools/lab/jack-lab.sh — Jack Streamer's fill copy (audit A1: a temporary name until synced, then the real name by a hard link)
# against Ms. Moverelli's run, Unraid's mover and the backup engine, for real on Tower. Runs ON Tower as root.
#
#   bash jack-lab.sh run <version> <story|all>     version = a staged tree under $MJ/tree (1.99.5, fix)
#   bash jack-lab.sh stories | clean | table
#
# What is real: Unraid's share `ljack` (made with Unraid's own «Add Share», primary pool cache = ZFS dataset cache/ljack,
# secondary array, include disk1 = XFS), shfs at /mnt/user/ljack, Jack's own run (jack-run.php of that version, mode --live:
# the fill's copy routine copyAll() for one file from its disk, as his page's live fetch starts it), Ms. Moverelli's Smart
# Mover of that version (custommover_run.sh --run, her office environment) with Jack's list as her exclude list, Unraid's
# move binary, Unraid's mover script (a copy whose only change is CFGPATH: a folder holding ljack.cfg alone, so no other
# share of Tower is moved), the backup engine of that version with the real lab's Kopia (real-lab.sh's functions).
# Lab-only: Jack's and her data folders under $MJ; his settings name a media server that is never asked (--live without an item).
#
# Deletes only inside /mnt/cache/ljack, /mnt/disk1/ljack (the lab share, checked by its comment) and $MJ/out.
set -u
# real-lab.sh's functions (Kopia, the engine, run_one) first, so that this file's own names win
source <(sed '/^case \${1:-} in/,$d' /mnt/cache/lab/tools/real-lab.sh)
MJ=/mnt/cache/lab/mj
SH=ljack
POOLD=/mnt/cache/$SH
DISKD=/mnt/disk1/$SH
USERD=/mnt/user/$SH
DIRREL="Filme/Ferien am See (2020)"
FILM="Ferien am See (2020).mkv"
REL="$SH/$DIRREL/$FILM"
SIZE_MB=${SIZE_MB:-1200}
STORIES=(watch mover-sync mover-rsync kill-moverelli kill-mover kill-backup giveback)

say() { printf '%s  %s\n' "$(date +%H:%M:%S)" "$*" | tee -a "${OUT:-$MJ/out}/lab.log" >&2; }
die() { say "STOP: $*"; exit 1; }
ms() { date +%s%3N; }

guard() {
    mkdir -p "$MJ/out"
    [[ $(id -u) == 0 && $(hostname) == Tower ]] || die "Tower, root only"
    tr -d '\r' < /boot/config/shares/$SH.cfg | grep -qx 'shareComment="uso-lab"' 2>/dev/null || die "share $SH is not the lab's"
    if ! zfs list -H -o name cache/$SH >/dev/null 2>&1 && [[ ! -e $POOLD ]]; then   # the move binary's «share root» took it: made anew as shfs does
        zfs create cache/$SH && chown nobody:users "$POOLD" && chmod 777 "$POOLD"
    fi
    [[ $(zfs get -H -o value mountpoint cache/$SH 2>/dev/null) == "$POOLD" ]] || die "cache/$SH not at $POOLD"
}
share_rm_all() {   # everything inside the lab share's folders on the pool and disk1 (never the folders themselves)
    local d e
    for d in "$POOLD" "$DISKD"; do
        [[ $d == /mnt/cache/ljack || $d == /mnt/disk1/ljack ]] || die "share_rm_all refused: $d"
        [[ -d $d && ! -L $d ]] || continue
        for e in "$d"/* "$d"/.[!.]*; do [[ -e $e || -L $e ]] && rm -rf --one-file-system -- "$e"; done
    done
}

# ------------------------------------------------------------------------------------------------ the share's files
fixture() {
    share_rm_all
    mkdir -p "$DISKD/$DIRREL" "$DISKD/Filme/Weihnachten zu Hause (2019)" "$POOLD/Filme/Skiurlaub (2021)"
    head -c "${SIZE_MB}M" /dev/urandom > "$DISKD/$DIRREL/$FILM"
    head -c 40000 /dev/urandom > "$DISKD/$DIRREL/Ferien am See (2020).srt"
    head -c 30M /dev/urandom > "$DISKD/Filme/Weihnachten zu Hause (2019)/Weihnachten zu Hause (2019).mkv"
    head -c 20M /dev/urandom > "$POOLD/Filme/Skiurlaub (2021)/Skiurlaub (2021).mkv"
    touch -d '2020-07-01 12:00' "$DISKD/$DIRREL/$FILM" "$DISKD/$DIRREL/Ferien am See (2020).srt"
    chown -R nobody:users "$DISKD" "$POOLD"; sync
    jtruth_take
}
jtruth_take() {  # sha256 of every file of the share, relative, over both bases (the content, wherever it lies)
    (cd "$USERD" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum) > "$OUT/truth"
    say "truth: $(wc -l < "$OUT/truth") files"
}
where_now() {   # where_now <file>: every file of the lab share on each base: base size sha path
    local b d
    for b in cache disk1; do
        d=/mnt/$b/$SH
        (cd "$d" 2>/dev/null && find . -type f -printf '%s\t%p\n' | LC_ALL=C sort -k2) | while IFS=$'\t' read -r sz p; do
            printf '%s\t%s\t%s\t%s\n' "$b" "$sz" "$(sha256sum < "$d/$p" | cut -c1-16)" "$p"
        done
    done > "$1"
}
# check_end <label> [between|final]: the invariant on the files (lost, broken, doubled on the array, temp copies left).
# 1.99.8: «between» — right after Unraid's own mover, which nobody can stop: a temp it carried to the array is a note (his next
# run removes it); «final» — after his next run: any temp copy left anywhere is red
check_end() {
    local f=$OUT/files-$1 sha p n bad=0 tmp mode=${2:-}
    where_now "$f"
    while read -r sha p; do
        sha=${sha:0:16}
        if ! awk -F'\t' -v p="$p" -v s="$sha" '$4 == p && $3 == s' "$f" | grep -q .; then
            echo "LOSS $1: $p not whole under its name anywhere" >> "$OUT/red"; bad=1
        fi
        n=$(awk -F'\t' -v s="$sha" '$1 == "disk1" && $3 == s' "$f" | wc -l)
        if (( n > 1 )) && [[ $mode == between ]]; then      # Unraid's mover carried the temp beside its original: his next run decides
            echo "DOUBLE-ARRAY (Unraid's mover, his next run cleans) $1: $p's content $n times on disk1" >> "$OUT/notes"
        elif (( n > 1 )); then
            echo "DOUBLE-ARRAY $1: $p's content $n times on disk1 ($(awk -F'\t' -v s="$sha" '$1 == "disk1" && $3 == s {print $4}' "$f" | tr '\n' ' '))" >> "$OUT/red"; bad=1
        fi
        n=$(awk -F'\t' -v s="$sha" '$3 == s' "$f" | wc -l)
        (( n > 1 )) && echo "TWICE $1: $p's content on $(awk -F'\t' -v s="$sha" '$3 == s {print $1":"$4}' "$f" | tr '\n' ' ')" >> "$OUT/notes"
    done < "$OUT/truth"
    tmp=$(awk -F'\t' '$4 ~ /\/\.uso-jack-copy-|\/\.[^\/]+\.[A-Za-z0-9]{6}$/ {print $1":"$4" ("$2" B)"}' "$f" | tr '\n' ' ')
    if [[ -n $tmp && $mode == final ]]; then echo "TEMP-LEFT $1: $tmp" >> "$OUT/red"; bad=1
    elif [[ -n $tmp ]]; then echo "TEMP $1: $tmp" >> "$OUT/notes"; fi
    if awk -F'\t' '$1 == "disk1" && $4 ~ /\/\.uso-jack-copy-/' "$f" | grep -q .; then
        if [[ $mode == between ]]; then echo "TEMP-ON-ARRAY (Unraid's mover, his next run cleans) $1: $(awk -F'\t' '$1 == "disk1" && $4 ~ /uso-jack-copy/ {print $4}' "$f" | tr '\n' ' ')" >> "$OUT/notes"
        else echo "TEMP-ON-ARRAY $1: $(awk -F'\t' '$1 == "disk1" && $4 ~ /uso-jack-copy/ {print $4}' "$f" | tr '\n' ' ')" >> "$OUT/red"; bad=1; fi
    fi
    say "check $1: $(awk -F'\t' '{print $1":"$4" "$2}' "$f" | sed 's#\./Filme/##' | tr '\n' ';')"
    return $bad
}

# ------------------------------------------------------------------------------------------------ watching
sampler_start() {   # every ~50 ms: what the pool, the disk and shfs show in the film's folder, rsync and sync processes
    (
        while :; do
            t=$(ms)
            p=$(cd "$POOLD/$DIRREL" 2>/dev/null && find . -maxdepth 1 -type f -printf '%f=%s,' 2>/dev/null)
            d=$(cd "$DISKD/$DIRREL" 2>/dev/null && find . -maxdepth 1 -type f -printf '%f=%s,' 2>/dev/null)
            u=$(cd "$USERD/$DIRREL" 2>/dev/null && find . -maxdepth 1 -type f -printf '%f=%s,' 2>/dev/null)
            loc=$(getfattr --only-values -n system.LOCATION "$USERD/$DIRREL/$FILM" 2>/dev/null)
            pr=$(pgrep -x rsync >/dev/null && echo R)$(pgrep -f '^sync -- ' >/dev/null && echo S)
            printf '%s\tpool[%s]\tdisk1[%s]\tuser[%s]\tloc=%s\t%s\n' "$t" "$p" "$d" "$u" "$loc" "$pr"
            sleep 0.05
        done
    ) > "$OUT/timeline" 2>/dev/null &
    SAMPLER=$!
}
sampler_stop() { kill "$SAMPLER" 2>/dev/null; wait "$SAMPLER" 2>/dev/null; }
reader_start() {   # a player: reads the film through /mnt/user from start to end, slowly at first, and hashes what it read
    ( exec 3<"$USERD/$DIRREL/$FILM" || exit 1
      { head -c 50M <&3; sleep 4; cat <&3; } | sha256sum | cut -c1-16 > "$OUT/reader.sha"
    ) 2>/dev/null &
    READER=$!
}
reader_check() {
    wait "$READER" 2>/dev/null
    local want; want=$(grep -F "  ./$DIRREL/$FILM" "$OUT/truth" | cut -c1-16)
    if [[ $(cat "$OUT/reader.sha" 2>/dev/null) == "$want" ]]; then say "player (read through /mnt/user during the fetch): whole"
    else echo "PLAYER read $(cat "$OUT/reader.sha" 2>/dev/null) want $want" >> "$OUT/red"; say "RED player read wrong data"; fi
}

# ------------------------------------------------------------------------------------------------ the tools
JD=""; MD=""; V=""; TREE=""
jack_setup() {
    JD=$MJ/data/$V-$ST/jack; rm -rf --one-file-system "$JD"; mkdir -p "$JD"
    cat > "$JD/mediacache_settings.json" <<EOF
{"cache_path": "/mnt/cache", "array_path": "/mnt/user0", "user_path": "/mnt/user", "array_disks_glob": "/mnt/disk[0-9]*",
 "min_free_percent": 1, "themes": false, "create_share_root": true,
 "instances": [{"servername": "lab", "type": "jellyfin", "url": "http://127.0.0.1:9", "api_key": "none", "path_mappings": {"/media": "/mnt/user"}}]}
EOF
    : > "$JD/mediacache_exclude.txt"
}
jack_env() {
    printf '%s\0' PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin HOME=/root LANG=C.UTF-8 \
        MEDIACACHE_DIR="$JD" MEDIACACHE_GIVE_BACK_FREE=1 "MEDIACACHE_RSYNC_ARGS=-aAX --numeric-ids" MEDIACACHE_PARALLEL_PER_DISK=1 \
        MEDIACACHE_PARALLEL_TOTAL=1 MEDIACACHE_LIVE_STATUS="$JD/live-status.json" MEDIACACHE_RESULT="$JD/status.json" MEDIACACHE_STOP="$JD/stop.json"
}
jack_fetch_bg() {  # Jack's live fetch of the film (his copy routine), in its own process group; JPID
    (cd / && mapfile -d '' E < <(jack_env); exec setsid env -i "${E[@]}" php "$TREE/agent/desks/jack-run.php" --live "$REL" --disk disk1 \
        </dev/null > "$OUT/jack-$1.out" 2>&1) &
    JPID=$!
}
jack_release() {   # his give-back of everything on his list (--release, the let-go's way)
    (cd / && mapfile -d '' E < <(jack_env); exec env -i "${E[@]}" php "$TREE/agent/desks/jack-run.php" --release </dev/null > "$OUT/jack-release-$1.out" 2>&1)
    say "jack --release ($1): exit $?, $(jq -c '{result, errors, warnings}' "$JD/status.json" 2>/dev/null)"
}
moverelli_setup() {
    MD=$MJ/data/$V-$ST/moverelli; rm -rf --one-file-system "$MD"; mkdir -p "$MD/shares" "$MD/run"
    cp /boot/config/shares/$SH.cfg "$MD/shares/"
    printf '[GLOBAL]\nmin_age=0\nage_stat=newest\nmove_when_used_above=0\nmove_prefer_shares=yes\nmover_debug=0\nmax_list=50\nglobal_excludes=%s\n' \
        "$JD/mediacache_exclude.txt" > "$MD/smart_mover.ini"
}
moverelli_run() {  # her real run as her page starts it (env of moverelliRun()), only the lab share in her shares folder
    (cd / && exec env -i PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin HOME=/root LANG=C.UTF-8 \
        CUSTOMMOVER_INI="$MD/smart_mover.ini" CUSTOMMOVER_LOG="$MD/smart_mover.log" CUSTOMMOVER_LOCK="$MD/smartmover.lock" \
        CUSTOMMOVER_STATUS="$MD/status.json" CUSTOMMOVER_STOP="$MD/office-stop.json" CUSTOMMOVER_SHARES_DIR="$MD/shares" \
        CUSTOMMOVER_MNT=/mnt OFFICE_RUN_DIR="$MD/run" CUSTOMMOVER_EXCLUDES_REQUIRED=1 CUSTOMMOVER_DISKS_INI=/var/local/emhttp/disks.ini \
        CUSTOMMOVER_MOVED="$MD/moved.jsonl" CUSTOMMOVER_MOVER_BIN=/usr/libexec/unraid/move \
        bash "$TREE/smartmover/custommover_run.sh" --run </dev/null > "$OUT/moverelli-$1.out" 2>&1)
    say "moverelli ($1): exit $?, $(jq -c '{result, moved, left, errors, kept}' "$MD/status.json" 2>/dev/null)"
    jq -c '.shares[]? | {share: .name, state, moved, left, left_codes}' "$MD/status.json" 2>/dev/null | head -3 >&2
}
mover_bin() {      # Unraid's mover, only CFGPATH changed (a folder with ljack.cfg alone); named …/mover so Unraid's pid check sees it
    mkdir -p "$MJ/bin/ljack" "$MJ/moverc"
    cp /boot/config/shares/$SH.cfg "$MJ/moverc/"
    sed 's#^CFGPATH="/boot/config/shares"$#CFGPATH="'"$MJ"'/moverc"#' /usr/local/sbin/mover > "$MJ/bin/ljack/mover"
    grep -q "^CFGPATH=\"$MJ/moverc\"" "$MJ/bin/ljack/mover" || die "mover copy: CFGPATH not changed"
    chmod 755 "$MJ/bin/ljack/mover"
}
mover_run() { (cd / && "$MJ/bin/ljack/mover" start </dev/null > "$OUT/mover-$1.out" 2>&1); say "unraid mover ($1): exit $?, $(tr '\n' ' ' < "$OUT/mover-$1.out" | cut -c1-200)"; }

# the moments
wait_tmp_whole() {   # fix: the temp copy is whole (rsync ended, its own temporary file renamed); 1.99.5: the real name on the pool, source still there
    local i want=$(( SIZE_MB * 1024 * 1024 )) t
    for (( i = 0; i < 1200; i++ )); do
        if [[ $V == 1.99.5 ]]; then
            [[ $(stat -c %s "$POOLD/$DIRREL/$FILM" 2>/dev/null) == "$want" && -e $DISKD/$DIRREL/$FILM ]] && return 0
        else
            for t in "$POOLD/$DIRREL"/.uso-jack-copy-*; do
                [[ $t =~ /\.uso-jack-copy-[0-9a-f]{12}$ && $(stat -c %s "$t" 2>/dev/null) == "$want" ]] && return 0
            done
        fi
        kill -0 "$JPID" 2>/dev/null || return 1
        sleep 0.02
    done
    return 1
}
wait_rsync() { local i; for (( i = 0; i < 500; i++ )); do pgrep -x rsync >/dev/null && return 0; sleep 0.02; done; return 1; }
jack_wait() { wait "$JPID" 2>/dev/null; local rc=$?; say "jack fetch ($1): exit $rc, $(jq -c '{result, errors, warnings, live}' "$JD/status.json" 2>/dev/null)"; grep -E 'ERROR|WARNING' "$OUT/jack-$1.out" | cut -c1-220 | head -5 >&2; }
jack_kill() { kill -KILL -- -"$JPID" 2>/dev/null; pkill -KILL -x rsync 2>/dev/null; wait "$JPID" 2>/dev/null; say "killed Jack's run (process group, rsync too)"; }

# ------------------------------------------------------------------------------------------------ the engine (real-lab's Kopia)
ENG_READY=0
engine_setup() {   # real-lab.sh's functions; a Kopia repository and the engine's setup for this story, only ljack (and the place)
    LAB=/mnt/cache/lab; SHARES=(ljack); SHARES0=(ljack); STORY_NOW=jack-$ST
    ENG=$TREE; DATA=$MJ/data/$V-$ST/ub; rm -rf --one-file-system "$DATA"; mkdir -m 700 -p "$DATA"
    mkdir -p "$LAB/bin"; place_make       # 1.99.8: the lab's notify stand-in and the backup place, made here when no real-lab story made them
    notify_stub; shares_cfg; cp /boot/config/shares/$SH.cfg "$LAB/shares-cfg/"
    k_container; repo_new "jack-lab/$V/$ST-$(date +%Y%m%d-%H%M%S)/"
    eng setup.sh --plan > "$OUT/setup-plan.out" 2>&1 || die "setup --plan failed"
    decisions "$DATA/state/setup-plan.json" > "$OUT/decisions.json"
    eng setup.sh --apply="$OUT/decisions.json" > "$OUT/setup-apply.out" 2>&1
    [[ $(jq -r .result "$DATA/state/setup-status.json") == ok ]] || die "setup --apply: $(jq -r .result "$DATA/state/setup-status.json")"
    ENG_READY=1
}
backup_run() {     # backup_run <label>: one real run; then what Kopia's newest ljack state holds
    local d=$OUT/backup-$1 id
    mkdir -p "$d"; minute_next; LAST_MIN=$(date +%Y%m%d%H%M)
    eng backup.sh > "$d/run.out" 2>&1
    cp -f "$DATA/state/status.json" "$d/" 2>/dev/null; cp -f "$DATA/state/parts-held.json" "$d/" 2>/dev/null
    say "backup ($1): $(jq -c '{result, errors, warnings, items: [.warning_items[]? | .code]}' "$d/status.json" 2>/dev/null)"
    id=$(k_snaps ljack | tail -1 | cut -d' ' -f1)
    [[ -n $id ]] || { echo "BACKUP $1: no Kopia state of ljack" >> "$OUT/red"; return; }
    OUT_SAVE=$OUT; k_manifest ljack "$id"; cp "$OUT/kopia/$id" "$d/kopia-newest"
    say "  kopia newest $id: $(awk '{print $2}' "$d/kopia-newest" | sed 's#\./##; s#Filme/##' | tr '\n' ';')"
    grep -q 'uso-jack-copy\|/\.[^/]*\.[A-Za-z0-9]\{6\}$' "$d/kopia-newest" && echo "BACKUP-TEMP $1: Kopia's newest state holds a temp copy: $(grep -o '[^/]*uso-jack-copy[^ ]*\|/\.[^/]*\.[A-Za-z0-9]\{6\}$' "$d/kopia-newest" | head -2 | tr '\n' ' ')" >> "$OUT/red"
    jq -e '.warning_items[]? | select(.code | test("^part_"))' "$d/status.json" >/dev/null 2>&1 && echo "HOLD $1: $(jq -c '[.warning_items[] | select(.code | test("^part_"))]' "$d/status.json")" >> "$OUT/red"
    [[ -s $d/parts-held.json ]] && jq -e 'length > 0' "$d/parts-held.json" >/dev/null 2>&1 && echo "HELD $1: $(head -c 300 "$d/parts-held.json")" >> "$OUT/notes"
}

# ------------------------------------------------------------------------------------------------ the stories
st_watch() {          # a fetch, watched: what each side and shfs show; a player reading through /mnt/user meanwhile
    sampler_start; reader_start; sleep 1
    jack_fetch_bg a; jack_wait a; sampler_stop; reader_check; check_end after-fetch
}
st_mover_sync() {     # Unraid's mover starts in the moment the copy is whole and not yet under its real name (its sync)
    sampler_start; jack_fetch_bg a
    if wait_tmp_whole; then say "the copy is whole (sync window) - Unraid's mover starts"; mover_run sync; else say "window missed"; echo "WINDOW missed" >> "$OUT/notes"; fi
    jack_wait a; sampler_stop; check_end after-fetch
    jack_fetch_bg b; jack_wait b; check_end after-next-fetch final
}
st_mover_rsync() {    # Unraid's mover starts while rsync copies
    sampler_start; jack_fetch_bg a
    wait_rsync && { sleep 0.5; say "rsync copies - Unraid's mover starts"; mover_run rsync; }
    jack_wait a; sampler_stop; check_end after-fetch
}
st_kill_moverelli() { # the run killed while the copy is whole (a power cut, an OOM kill), then her run, then Jack again
    jack_fetch_bg a
    wait_tmp_whole && jack_kill || { say "window missed"; jack_wait a; }
    check_end after-kill
    moverelli_run after-kill; check_end after-moverelli
    jack_fetch_bg b; jack_wait b; check_end after-next-fetch final
    moverelli_run after-next; check_end after-moverelli-2 final
}
st_kill_mover() {     # killed as above, then Unraid's mover (the Move button), then Jack again
    jack_fetch_bg a
    wait_tmp_whole && jack_kill || { say "window missed"; jack_wait a; }
    check_end after-kill
    mover_run after-kill; check_end after-mover between
    jack_fetch_bg b; jack_wait b; check_end after-next-fetch final
}
st_kill_backup() {    # killed as above, then backup runs, Jack again, backups again
    engine_setup
    backup_run before
    jack_fetch_bg a
    wait_tmp_whole && jack_kill || { say "window missed"; jack_wait a; }
    check_end after-kill
    backup_run after-kill
    jack_fetch_bg b; jack_wait b; check_end after-next-fetch final
    backup_run after-fetch-1; backup_run after-fetch-2
}
st_giveback() {       # a fetch, then his give-back (--release) through Unraid's move binary, then her run
    jack_fetch_bg a; jack_wait a; check_end after-fetch
    say "his list: $(grep -c . "$JD/mediacache_exclude.txt") lines"
    jack_release a; check_end after-release
    moverelli_run after-release; check_end after-moverelli
}

story() {
    V=$1; ST=$2; TREE=$MJ/tree/$V
    [[ -f $TREE/agent/desks/jack-run.php ]] || die "no tree $TREE"
    OUT=$MJ/out/$V/$ST; [[ -e $OUT ]] && mv "$OUT" "$OUT.before-$(date +%H%M%S)"
    mkdir -p "$OUT"; : > "$OUT/red"; : > "$OUT/notes"
    say "=== $V / $ST"
    pgrep -f '/usr/local/sbin/mover start' >/dev/null && die "Unraid's mover runs"
    guard
    fixture; jack_setup; moverelli_setup; mover_bin
    "st_${ST//-/_}"
    pgrep -f "$MJ" | grep -v $$ >/dev/null && say "note: lab processes still there: $(pgrep -af "$MJ" | grep -v $$ | head -3)"
    if [[ -s $OUT/red ]]; then printf '%s\t%s\tred\t%s\n' "$ST" "$V" "$(sort -u "$OUT/red" | tr '\n' ';')"
    else printf '%s\t%s\tgreen\t%s\n' "$ST" "$V" "$(sort -u "$OUT/notes" | head -3 | tr '\n' ';')"; fi | tee "$OUT/verdict" >&2
    [[ $ENG_READY == 1 ]] && { eng backup.sh --unmount > "$OUT/unmount.out" 2>&1; ENG_READY=0; }
    return 0
}

case ${1:-} in
    run) guard; mkdir -p "$MJ/out"
        if [[ $3 == all ]]; then for st in "${STORIES[@]}"; do story "$2" "$st"; done; else story "$2" "$3"; fi ;;
    table) cat "$MJ"/out/*/*/verdict 2>/dev/null ;;
    stories) printf '%s\n' "${STORIES[@]}" ;;
    clean) guard; share_rm_all; docker stop uso-lab-kopia >/dev/null 2>&1; say "clean: lab share emptied, Kopia stopped" ;;
    *) sed -n '2,8p' "$0"; exit 2 ;;
esac
