#!/bin/bash
# tools/lab/real-lab.sh — the real ZFS + Kopia lab (PLAN step 3 after the audit of 2026-12-09). Runs ON Tower as root.
#
# One question: after N runs, are the old Kopia states still there, and is what went up whole? Each story:
#   fresh file-backed pools with known files -> the engine's setup (--plan, then --apply with the lab's decisions)
#   -> run -> event -> run -> run -> run -> check. Every run is the engine's real backup.sh, started as the page's
#   «Back up now» starts it (cwd /, stdin /dev/null, UB_DATA set; one run a minute).
#
#   bash real-lab.sh run <version> <story|all>   e.g.  run 1.99.5 control   ·   run 1.99.3 all
#   bash real-lab.sh stories                     the stories and their events
#   bash real-lab.sh clean                       lab pools exported, their files removed, the lab container stopped
#   bash real-lab.sh table                       the verdicts so far, story x version
#
# The engines lie in $LAB/eng/<version>/backup (staged from the Mac: git archive <ref> backup public/desks/backup/lang |
# ssh uso-test 'mkdir -p /mnt/cache/lab/eng/<v> && tar -x -C /mnt/cache/lab/eng/<v>'). Evidence: $LAB/out/<version>/<story>/.
#
# What is the lab's, and nothing else is touched: the dataset cache/lab ($LAB) and its child cache/lab/place mounted at
# /mnt/cache/labplace (the backup place: the engine reaches it through /mnt/user, so it must be a real top folder of an
# Unraid pool - it stays from story to story, as a place does); the pools labp, labq and disk9 (an array disk's stand-in: a ZFS pool mounted at /mnt/disk9, as Tower's disk2 is a ZFS array disk), each
# a file under $LAB/img; the container uso-lab-kopia; the S3 bucket lab-real on USOTest4 (a prefix per story and run);
# the engine's data folder per story under $LAB/data. Every pool command checks the pool's device is a file under
# $LAB/img; rm only below $LAB/restore and $LAB/img.
#
# Deviations from a real «Back up now», each for the lab's isolation: UB_DATA is a fresh folder per story; Unraid's notify
# is a stub writing $LAB/out/notify.log; the engine's staging folder is /run/uso-lab-stage; UB_SHARES_CFG is
# $LAB/shares-cfg = Tower's share configs plus one per lab share (the lab's pools aren't Unraid's, so Unraid has no
# config for their shares - without one the engine takes an emptied share for one deleted in Unraid, rule 2.69).
#
# Secrets: $LAB/secret (0700): s3.env (the gateway's keys, piped there), kopia.pw, vault.key, ui.env. They go into Kopia
# only on stdin; never on a command line, never in a log of the lab.
#
# The invariant, checked after every run for every lab share (not the mechanism):
#   LOSS    no state of the share listed in the repository is whole any more (whole = the files and their sha256 as they
#           were before the event, all of them)
#   SILENT  the newest state is not whole and the run did not say so (result ok or warnings, and no warning or error
#           item names the share)
#   SNAP    a ZFS snapshot vanished during a run that is not named uso-backup-* (pools imported before and after)
#   a story is red when one of them happened after any run; the pre-event states that retention replaced by a newer
#   whole state are listed apart (that is Kopia's retention doing its job, keep_latest 2)
set -u
LAB=${LAB:-/mnt/cache/lab}
LAB_DS=cache/lab
POOLS=(labp labq disk9)
KC=uso-lab-kopia
MROOT=/mnt/addons/uso-lab/snapshots
S3_EP=192.168.7.193:7070
BUCKET=lab-real
SHARES=(ldocs lmedia larr lmov ldata)    # the shares checked (names no share of Tower has); labplace is the place
SHARES0=("${SHARES[@]}")                  # a story may add one (fx_<story>); each story starts with these
PLACE=labplace
STORIES=(control key export disk copy-away copy-over mover newserver split-rule flash-gz pool-over)
RUNS_AFTER=3
STORY_NOW=""

say() { printf '%s  %s\n' "$(date +%H:%M:%S)" "$*" | tee -a "${OUT:-$LAB/out}/lab.log" >&2; }
die() { say "STOP: $*"; exit 1; }

guard_host() {
    [[ $(id -u) == 0 ]] || die "run as root"
    [[ $(hostname) == Tower ]] || die "Tower only (this is $(hostname))"
    [[ $(zfs get -H -o value mountpoint "$LAB_DS" 2>/dev/null) == "$LAB" ]] || die "$LAB_DS is not mounted at $LAB"
    mountpoint -q "$LAB" || die "$LAB is not mounted"
}

# ------------------------------------------------------------------------------------------------- guards for deleting
lab_rm() {    # lab_rm <path> - only below $LAB/restore/ or $LAB/img/, never a link, never ..
    local p=$1
    [[ $p == "$LAB"/restore/?* || $p == "$LAB"/img/?* ]] || die "lab_rm refused: $p"
    [[ $p == *..* ]] && die "lab_rm refused (..): $p"
    [[ -L $p ]] && die "lab_rm refused (link): $p"
    [[ -e $p ]] || return 0
    rm -rf --one-file-system -- "$p"
}
is_lab_pool() { local p; for p in "${POOLS[@]}"; do [[ $1 == "$p" ]] && return 0; done; return 1; }
# pool_lab_dev <pool>: 0 when the pool is imported and every device of it is a file under $LAB/img
pool_lab_dev() {
    local p=$1 d n=0
    is_lab_pool "$p" || return 1
    while read -r d _; do
        [[ $d == /* ]] || continue
        n=$((n+1))
        [[ $d == "$LAB"/img/* ]] || return 1
    done < <(zpool list -v -H -P "$p" 2>/dev/null | awk -F'\t' 'NR>1 {print $2}')
    (( n > 0 ))
}
pool_imported() { zpool list -H -o name "$1" >/dev/null 2>&1; }

pool_make() {   # pool_make <pool> [image name]
    local p=$1 img=$LAB/img/${2:-$1}.img
    is_lab_pool "$p" || die "pool_make: $p is not a lab pool"
    pool_imported "$p" && die "pool_make: a pool $p is imported already"
    mountpoint -q "/mnt/$p" && die "pool_make: something is mounted at /mnt/$p"
    [[ -e $img ]] && die "pool_make: $img is there already"
    truncate -s 1G "$img" || die "pool_make: no image"
    zpool create -f -o ashift=12 -o cachefile=none -m "/mnt/$p" -O atime=off -O compression=lz4 "$p" "$img" \
        || die "pool_make: zpool create $p failed"
    pool_lab_dev "$p" || die "pool_make: $p isn't on $img"
}
pool_away() {   # pool_away <pool>: exported (a lab pool only)
    local p=$1 i
    pool_imported "$p" || return 0
    pool_lab_dev "$p" || die "pool_away: $p is not the lab's (its device isn't under $LAB/img)"
    for i in 1 2 3 4 5; do
        zpool export "$p" 2>/dev/null && return 0
        sleep 3
    done
    zpool export "$p" || die "pool_away: zpool export $p failed"
}
pool_back() {   # pool_back <pool> [image name]: imported again from its image
    local p=$1 img=$LAB/img/${2:-$1}.img
    is_lab_pool "$p" || die "pool_back: $p is not a lab pool"
    pool_imported "$p" && return 0
    zpool import -o cachefile=none -d "$img" "$p" || die "pool_back: import $p failed"
}
pools_clear() { # every lab pool exported and its image removed; the empty mount folders too
    local p f
    for p in "${POOLS[@]}"; do pool_away "$p"; done
    for f in "$LAB"/img/*.img; do [[ -e $f ]] && lab_rm "$f"; done
    for p in "${POOLS[@]}"; do [[ -d /mnt/$p ]] && ! mountpoint -q "/mnt/$p" && rmdir "/mnt/$p" 2>/dev/null; done
    return 0
}

# --------------------------------------------------------------------------------------------------------- fixtures
place_make() {  # the backup place: cache/lab/place at /mnt/cache/$PLACE, made once
    if zfs list -H -o name "$LAB_DS/place" >/dev/null 2>&1; then
        [[ $(zfs get -H -o value mountpoint "$LAB_DS/place") == "/mnt/cache/$PLACE" ]] || die "$LAB_DS/place has another mount point"
        return 0
    fi
    [[ -e /mnt/cache/$PLACE ]] && die "/mnt/cache/$PLACE is there already and isn't the lab's"
    zfs create -o "mountpoint=/mnt/cache/$PLACE" "$LAB_DS/place" || die "no place"
    [[ -d /mnt/user/$PLACE ]] || say "note: /mnt/user/$PLACE isn't there (yet)"
}
fx_files() {    # fx_files <dir> <name> <count>: files of 1..200 KiB of random bytes, in three folders and the top
    local dir=$1 name=$2 n=$3 i sub
    for (( i = 1; i <= n; i++ )); do
        case $(( i % 4 )) in 0) sub=$dir ;; *) sub=$dir/f$(( i % 4 )) ;; esac
        mkdir -p "$sub"
        head -c $(( (i * 7919 % 200 + 1) * 1024 )) /dev/urandom > "$sub/$name-$i.bin"
    done
}
fixture() {     # the pools, the shares as datasets, the files
    local p
    for p in "${POOLS[@]}"; do pool_make "$p"; done
    place_make
    zfs create labp/ldocs; fx_files /mnt/labp/ldocs docs 8
    zfs create -o encryption=on -o keyformat=raw -o "keylocation=file://$LAB/secret/vault.key" labp/ldocs/vault
    fx_files /mnt/labp/ldocs/vault vault 5
    zfs create labp/lmedia; fx_files /mnt/labp/lmedia media-p 6
    zfs create labq/lmedia; fx_files /mnt/labq/lmedia media-q 6
    zfs create labp/larr; fx_files /mnt/labp/larr arr-p 6
    zfs create disk9/larr; fx_files /mnt/disk9/larr arr-d 6
    zfs create labp/lmov; fx_files /mnt/labp/lmov mov 12
    zfs create labp/ldata; fx_files /mnt/labp/ldata data 8
    zfs snapshot labp/ldata@lab-old          # the stale copy of story copy-over comes from here (not the engine's)
    fx_files /mnt/labp/ldata/new data-new 3
    head -c 5000 /dev/urandom > /mnt/labp/ldata/data-4.bin
    declare -F "fx_${STORY_NOW//-/_}" >/dev/null && "fx_${STORY_NOW//-/_}"
    sync
}

# manifest of a tree: "sha256  ./path" sorted, without the engine's own .uso-backup folders
tree_manifest() { (cd "$1" 2>/dev/null && find . -type f ! -path '*/.uso-backup/*' -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum); }
truth_take() {  # the files of each lab share as they are now, over all bases -> $OUT/truth/<share>
    local s b
    mkdir -p "$OUT/truth"
    for s in "${SHARES[@]}"; do
        for b in "${POOLS[@]}"; do
            [[ -d /mnt/$b/$s ]] && tree_manifest "/mnt/$b/$s"
        done | LC_ALL=C sort -k2 > "$OUT/truth/$s"
        if declare -F "truth_${STORY_NOW//-/_}" >/dev/null; then "truth_${STORY_NOW//-/_}" "$s" < "$OUT/truth/$s" > "$OUT/truth/$s.new"; mv "$OUT/truth/$s.new" "$OUT/truth/$s"; fi
        say "truth $s: $(wc -l < "$OUT/truth/$s") files"
    done
}

# ------------------------------------------------------------------------------------------------------------ Kopia
kx() { timeout "${KX_T:-300}" docker exec "$KC" kopia --no-progress "$@"; }
kx_secret() {   # stdin: repository password, access key, secret key - then kopia <args>
    timeout "${KX_T:-300}" docker exec -i "$KC" sh -c 'IFS= read -r KOPIA_PASSWORD; IFS= read -r AWS_ACCESS_KEY_ID
        IFS= read -r AWS_SECRET_ACCESS_KEY; export KOPIA_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY
        exec kopia --no-progress "$@"' sh "$@"
}
# without $LAB/secret/s3.env (no gateway's keys): a filesystem repository under $LAB/repo (the container's /labrepo), the password alone
k_secrets() {
    if [[ -f $LAB/secret/s3.env ]]; then ( . "$LAB/secret/s3.env"; printf '%s\n%s\n%s\n' "$(cat "$LAB/secret/kopia.pw")" "$ROOT_ACCESS_KEY_ID" "$ROOT_SECRET_ACCESS_KEY" )
    else printf '%s\n\n\n' "$(cat "$LAB/secret/kopia.pw")"; fi
}
k_up() { timeout 10 docker exec "$KC" sh -c 'nc -z 127.0.0.1 51515' >/dev/null 2>&1; }
k_container() {  # the lab's Kopia: imagegenius/kopia as root, the one mapping (Read Only - Slave), a restore folder of the lab
    if ! docker inspect "$KC" >/dev/null 2>&1; then
        [[ -f $LAB/secret/ui.env ]] || die "no $LAB/secret/ui.env (USERNAME=, PASSWORD= for the container's own UI)"
        mkdir -p "$MROOT" "$LAB/kopia/config" "$LAB/kopia/cache" "$LAB/kopia/logs" "$LAB/restore" "$LAB/repo"; chmod 700 "$LAB/kopia" "$LAB/repo"
        docker run -d --name "$KC" --restart no --env-file "$LAB/secret/ui.env" -e PUID=0 -e PGID=0 -e TZ=Europe/Zurich \
            -e KOPIA_PERSIST_CREDENTIALS_ON_CONNECT=true -v "$LAB/kopia/config:/config" -v "$LAB/kopia/cache:/cache" \
            -v "$LAB/kopia/logs:/logs" -v "$MROOT:/uso:ro,slave" -v "$LAB/restore:/labrestore" -v "$LAB/repo:/labrepo" --label uso.lab=real-lab \
            ghcr.io/imagegenius/kopia >/dev/null || die "$KC: docker run failed"
    fi
    mkdir -p "$MROOT"
    [[ $(docker inspect -f '{{.State.Running}}' "$KC") == true ]] || docker start "$KC" >/dev/null || die "$KC doesn't start"
}
repo_new() {    # repo_new <prefix>: a new repository in the bucket, Kopia connected to it, the container restarted
    local prefix=$1 i
    k_container
    kx repository disconnect >/dev/null 2>&1
    if [[ -f $LAB/secret/s3.env ]]; then
        k_secrets | kx_secret repository create s3 --bucket="$BUCKET" --endpoint="$S3_EP" --disable-tls --prefix="$prefix" \
            --override-username=root --override-hostname=uso-lab >/dev/null 2>"$OUT/repo-create.err" \
            || die "no repository at s3:$BUCKET/$prefix ($(tail -1 "$OUT/repo-create.err"))"
    else
        mkdir -p "$LAB/repo/$prefix"
        k_secrets | kx_secret repository create filesystem --path="/labrepo/$prefix" \
            --override-username=root --override-hostname=uso-lab >/dev/null 2>"$OUT/repo-create.err" \
            || die "no repository at $LAB/repo/$prefix ($(tail -1 "$OUT/repo-create.err"))"
    fi
    timeout 120 docker restart "$KC" >/dev/null || die "$KC: restart failed"
    for (( i = 0; i < 45; i++ )); do k_up && break; sleep 2; done
    k_up || die "$KC: its server isn't up after the restart"
    say "kopia: repository $([[ -f $LAB/secret/s3.env ]] && echo "s3:$BUCKET" || echo "$LAB/repo")/$prefix"
}
# the snapshots of a share's source, oldest first: "<id> <startTime>"
k_snaps() { KX_T=120 kx snapshot list --json "/uso/$1" 2>/dev/null | jq -r 'sort_by(.startTime)[] | "\(.id) \(.startTime)"'; }
# manifest of one Kopia snapshot (restored into the lab's restore folder, read, removed), cached by id
k_manifest() {  # k_manifest <share> <id> -> $OUT/kopia/<id>
    local s=$1 id=$2 dst=$LAB/restore/$2 m=$OUT/kopia/$2 top b flat=1
    mkdir -p "$OUT/kopia"
    [[ -s $m || -f $m.done ]] && return 0
    lab_rm "$dst"
    KX_T=300 kx snapshot restore "$id" "/labrestore/$id" >/dev/null 2>>"$OUT/kopia/restore.err" \
        || { say "kopia: restore of $s $id failed"; return 1; }
    # a share that is one subfolder per base (split layout): Kopia sees <share>/<base>/... - flattened when every top
    # entry is a lab base
    for top in "$dst"/* "$dst"/.[!.]*; do
        [[ -e $top ]] || continue
        b=${top##*/}; is_lab_pool "$b" && [[ -d $top ]] || { flat=0; break; }
    done
    if (( flat )) && compgen -G "$dst/*" >/dev/null; then
        for top in "$dst"/*; do tree_manifest "$top"; done | LC_ALL=C sort -k2 > "$m"
        echo "flattened (one folder per base)" > "$m.note"
    else
        tree_manifest "$dst" | LC_ALL=C sort -k2 > "$m"
    fi
    touch "$m.done"
    lab_rm "$dst"
}

# --------------------------------------------------------------------------------------------------------- the engine
ENG=""; DATA=""
eng() {         # eng <script> [args]: as the office's backupLaunch() starts it (atd: cwd /, stdin /dev/null)
    local script=$1; shift
    (cd / && env -i PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin HOME=/root TERM=dumb \
        UB_DATA="$DATA" UB_NOTIFY_BIN="$LAB/bin/notify" UB_STAGE=/run/uso-lab-stage UB_SHARES_CFG="$LAB/shares-cfg" \
        /bin/bash "$ENG/backup/$script" "$@" </dev/null)
}
shares_cfg() {  # Unraid's share configs as the engine reads them: Tower's own, and one for each lab share (a real share
    local s      # has one; without it the engine's 2.69 rule takes an emptied share for one deleted in Unraid)
    rm -rf --one-file-system "$LAB/shares-cfg.new"; mkdir -p "$LAB/shares-cfg.new"
    cp -p /boot/config/shares/*.cfg "$LAB/shares-cfg.new/" 2>/dev/null
    for s in "${SHARES[@]}"; do printf 'shareComment="real lab"\nshareUseCache="yes"\n' > "$LAB/shares-cfg.new/$s.cfg"; done
    rm -rf --one-file-system "$LAB/shares-cfg"; mv "$LAB/shares-cfg.new" "$LAB/shares-cfg"
}
notify_stub() {  # Unraid's notify, replaced for the lab: what the engine would have told, in a file
    cat > "$LAB/bin/notify" <<EOF
#!/bin/bash
printf '%s %s\n' "\$(date +%H:%M:%S)" "\$*" >> "$LAB/out/notify.log"
EOF
    chmod 755 "$LAB/bin/notify"
}
LAST_MIN=""
minute_next() { # one real run a minute: wait for a minute no run started in (this one, or any run whose snapshots are
    while [[ $(date +%Y%m%d%H%M) == "$LAST_MIN" ]] \
        || zfs list -H -t snapshot -o name 2>/dev/null | grep -q "@uso-backup-$(date +%Y%m%d-%H%M)$"; do sleep 2; done
}                 # there - the place on cache keeps them from story to story)

decisions() {   # decisions <plan> -> the lab's decisions: the lab shares to Kopia, everything else of Tower off; a story's own on top
    local more='{}'
    declare -F "dec_${STORY_NOW//-/_}" >/dev/null && more=$("dec_${STORY_NOW//-/_}")
    jq --argjson more "$more" --arg place "$PLACE" --arg mroot "$MROOT" --arg kc "$KC" --argjson lab "$(printf '%s\n' "${SHARES[@]}" | jq -R . | jq -s .)" '
        ([.shares[]?.name] | map(select(. != null))) as $all
        | (reduce $all[] as $s ({}; . + {("share|\($s)|mode"): (if ($lab | index($s)) or $s == $place then "kopia" else "off" end)}))
        + (reduce ($lab[]) as $s ({}; . + {("share|\($s)|retention"): "2 0 0"}))
        + (reduce ([.vms[]?.name] | map(select(. != null)))[] as $v ({}; . + {("vm|\($v)|mode"): "off", ("vm|\($v)|prepare"): "none"}))
        + {"general|dumps_share": $place, "general|mount_root": $mroot, "general|view_root": "/mnt/addons/uso-lab/btrfs-snap",
           "general|notify_success": "yes", "zfs|retention": "7 4 6",
           "kopia|enabled": "yes", "kopia|container": $kc,
           "kopia|keep_latest": "2", "kopia|keep_hourly": "0", "kopia|keep_daily": "0", "kopia|keep_weekly": "0",
           "kopia|keep_monthly": "0", "kopia|keep_annual": "0",
           "flash|mode": "off", "libvirt|mode": "off", "docker|stop": "none"} + $more' "$1"
}

snaps_all() { zfs list -H -t snapshot -o name 2>/dev/null | LC_ALL=C sort; }

# --------------------------------------------------------------------------------------------------------- one run
RUN_N=0
run_one() {     # run_one <label>: a real run, then the evidence and the invariant
    local label=$1 dir rc res s ids id newest whole_any latest_whole loud n_pre kept gone
    RUN_N=$((RUN_N+1))
    dir=$OUT/run$RUN_N-$label; mkdir -p "$dir"
    zpool list -H -o name | LC_ALL=C sort > "$dir/pools-before"
    snaps_all > "$dir/snaps-before"
    minute_next
    LAST_MIN=$(date +%Y%m%d%H%M)
    local t0; t0=$(date +%s)
    eng backup.sh > "$dir/run.out" 2>&1; rc=$?
    zpool list -H -o name | LC_ALL=C sort > "$dir/pools-after"
    snaps_all > "$dir/snaps-after"
    cp -f "$DATA/state/status.json" "$dir/status.json" 2>/dev/null
    cp -f "$DATA/state/parts-held.json" "$dir/parts-held.json" 2>/dev/null
    res=$(jq -r '.result // "?"' "$dir/status.json" 2>/dev/null)
    if (( $(jq -r '.started // 0' "$dir/status.json" 2>/dev/null || echo 0) < t0 - 5 )); then
        echo "INVALID run $RUN_N ($label) did not start: $(tail -1 "$dir/run.out")" >> "$OUT/red"
        say "  INVALID: the run did not start ($(tail -1 "$dir/run.out" | cut -c1-120))"
    fi
    say "run $RUN_N ($label): exit $rc, result $res, $(jq -r '[.errors, .warnings] | "errors \(.[0]) warnings \(.[1])"' "$dir/status.json" 2>/dev/null)"
    jq -r '.warning_items[]? | "  item \(.code) \(.params | tostring)"' "$dir/status.json" 2>/dev/null | head -20 | tee -a "$dir/items" >&2
    # SNAP: what vanished in pools imported before and after, not named uso-backup-*
    comm -23 "$dir/snaps-before" "$dir/snaps-after" | while read -r s; do
        grep -qx "${s%%/*}" "$dir/pools-after" && grep -qx "${s%%@*}" <(zfs list -H -o name -r "${s%%/*}" 2>/dev/null) && echo "$s"
    done > "$dir/destroyed"
    grep -v '@uso-backup-[0-9]\{8\}-[0-9]\{4\}$' "$dir/destroyed" > "$dir/destroyed-foreign"
    [[ -s $dir/destroyed-foreign ]] && { echo "SNAP $(tr '\n' ' ' < "$dir/destroyed-foreign")" >> "$OUT/red"; say "  RED SNAP: $(tr '\n' ' ' < "$dir/destroyed-foreign")"; }
    say "  destroyed: $(wc -l < "$dir/destroyed") ($(grep -c '^lab\|^disk9' "$dir/destroyed") in lab pools)"
    # Kopia: every share's states, each one whole or not
    for s in "${SHARES[@]}"; do
        k_snaps "$s" > "$dir/k-$s"
        whole_any=0; latest_whole=0; newest=""
        while read -r id _; do
            [[ -z $id ]] && continue
            k_manifest "$s" "$id" || continue
            newest=$id
            if cmp -s "$OUT/kopia/$id" "$OUT/truth/$s"; then whole_any=1; echo "$id whole" >> "$dir/k-$s.judged"
            else echo "$id not-whole $(wc -l < "$OUT/kopia/$id")/$(wc -l < "$OUT/truth/$s") files, $(comm -23 <(sort "$OUT/truth/$s") <(sort "$OUT/kopia/$id") | wc -l) of the truth missing or changed" >> "$dir/k-$s.judged"; fi
        done < "$dir/k-$s"
        [[ -n $newest ]] && cmp -s "$OUT/kopia/$newest" "$OUT/truth/$s" && latest_whole=1
        # loud: the run said something about this share (an error or warning item naming it, or result errors/failed)
        loud=0
        case $res in errors|failed|aborted) loud=1 ;; esac
        jq -e --arg s "$s" '[.warning_items[]? | .params | tostring | test("\"" + $s + "\"|\\b" + $s + "\\b")] | any' "$dir/status.json" >/dev/null 2>&1 && loud=1
        n_pre=$(cat "$OUT/pre-$s" 2>/dev/null | wc -l)
        kept=$(grep -cxFf <(cut -d' ' -f1 "$OUT/pre-$s" 2>/dev/null) <(cut -d' ' -f1 "$dir/k-$s") 2>/dev/null || true)
        printf '%s run%d %s states=%d whole_any=%d newest_whole=%d loud=%d pre_kept=%s/%s\n' "$s" "$RUN_N" "$label" \
            "$(wc -l < "$dir/k-$s")" "$whole_any" "$latest_whole" "$loud" "${kept:-0}" "$n_pre" >> "$OUT/judged"
        if (( !whole_any )); then
            echo "LOSS $s after run $RUN_N ($label): no whole state left ($(wc -l < "$dir/k-$s") listed)" >> "$OUT/red"
            say "  RED LOSS $s: no whole state left"
        fi
        if (( !latest_whole && !loud )) && [[ -n $newest ]]; then
            gone=$(sed -n "s/^$newest //p" "$dir/k-$s.judged")
            echo "SILENT $s run $RUN_N ($label): result $res, newest state $gone, no word" >> "$OUT/red"
            say "  RED SILENT $s: result $res, newest $gone"
        fi
    done
    declare -F "judge_${STORY_NOW//-/_}" >/dev/null && "judge_${STORY_NOW//-/_}" "$dir" "$label" "$res"
    return 0
}

# --------------------------------------------------------------------------------------------------------- the stories
ev_key()       { zfs unmount labp/ldocs/vault && zfs unload-key labp/ldocs/vault; }
ev_export()    { pool_away labq; }
ev_disk()      { zfs unmount disk9/larr && zfs unmount disk9; }
ev_copy_away() { # a zfs send -R copy of the share (with the engine's last snapshot) left unmounted, the original's mount point
    local snap; snap=$(zfs list -H -t snapshot -o name -s creation labp/ldata | grep '@uso-backup-' | tail -1)
    [[ -n $snap ]] || return 1
    zfs send -R "$snap" | zfs recv -u -o mountpoint=/mnt/labp/ldata labq/ldata-copy
}
ev_copy_over() { # a stale copy (older than the last run) mounted at the share's place, on top of the original
    zfs send labp/ldata@lab-old | zfs recv -u -o mountpoint=/mnt/labp/ldata labq/ldata-old && zfs mount -O labq/ldata-old
}
ev_mover()     { # the mover stopped half-way: half of the files went from the pool to the array disk
    local f n=0
    zfs create disk9/lmov || return 1
    while IFS= read -r -d '' f; do
        n=$((n+1)); (( n % 2 )) || continue
        mkdir -p "/mnt/disk9/lmov/$(dirname "${f#/mnt/labp/lmov/}")"
        cp -a "$f" "/mnt/disk9/lmov/${f#/mnt/labp/lmov/}" && rm -f -- "$f"
    done < <(find /mnt/labp/lmov -type f -print0 | LC_ALL=C sort -z)
    sync
}
ev_newserver() { # the settings and the data folder on a new server: the data pools new and empty under the old names
    local p                                       # (the backup place on cache came along)
    for p in labp labq disk9; do pool_away "$p"; mv "$LAB/img/$p.img" "$LAB/img/$p-old.img"; pool_make "$p"; done
    zfs create labp/ldocs; zfs create -o encryption=on -o keyformat=raw -o "keylocation=file://$LAB/secret/vault.key" labp/ldocs/vault
    zfs create labp/lmedia; zfs create labq/lmedia; zfs create labp/larr; zfs create disk9/larr; zfs create labp/lmov; zfs create labp/ldata
}
ev_control()   { :; }
# split-rule (1.99.6, audit engine-rest F1): share lmedia lies on labp and labq and has a child dataset (split: one subfolder per
# base in its source); the user leaves out a folder named «labq» (the office writes /labq/). The truth is everything but that folder
fx_split_rule() {
    zfs create labp/lmedia/sub; fx_files /mnt/labp/lmedia/sub media-sub 4
    fx_files /mnt/labp/lmedia/labq skip-p 3; fx_files /mnt/labq/lmedia/labq skip-q 2
}
dec_split_rule() { jq -n '{"share|lmedia|kopia_ignore": ["/labq/"]}'; }
truth_split_rule() { if [[ $1 == lmedia ]]; then grep -v '  \./labq/'; else cat; fi; }
ev_split_rule() { :; }
# flash-gz (1.99.6, audit engine-rest F2): the flash as an archive in the place (flash mode tar; tar_exclude ./* - the archive holds
# no file of Tower's flash), a rule for all "*.gz". Red when the place's newest Kopia state lacks flash.tar.gz and the run didn't say so
dec_flash_gz() { jq -n '{"flash|mode": "tar", "flash|tar_exclude": ["./*"], "kopia|ignore": ["*.gz"]}'; }
ev_flash_gz() { :; }
judge_flash_gz() {
    local dir=$1 label=$2 res=$3 id in=0 said=0
    id=$(k_snaps "$PLACE" | tail -1 | cut -d' ' -f1)
    [[ -n $id ]] && KX_T=120 kx ls -r "$id" 2>/dev/null | grep -q 'flash/flash\.tar\.gz$' && in=1
    jq -e '[.warning_items[]? | select(.code == "flash_archive_out")] | length > 0' "$dir/status.json" >/dev/null 2>&1 && said=1
    jq -e '[.items[]? | select(.code == "flash_archive_out")] | length > 0' "$DATA/state/drift.json" >/dev/null 2>&1 && said=$((said + 2))
    printf 'flash run%d %s place_state=%s archive_in=%d said=%d result=%s\n' "$RUN_N" "$label" "${id:-none}" "$in" "$said" "$res" >> "$OUT/judged"
    if (( !in && said != 3 )); then
        echo "SILENT flash run $RUN_N ($label): flash.tar.gz not in the place's offsite copy, said: $said (1 run, 2 check), result $res" >> "$OUT/red"
        say "  RED SILENT flash: flash.tar.gz not offsite, said $said"
    fi
}

# pool-over (1.99.6, review C2): share lloose is a plain folder in the root dataset of labq (which also holds half of lmedia); a
# recursive copy of labq, older (one file of each share's part there has other content now, the names are the same), mounted at
# /mnt/labq on top, its child at lmedia's place too. Red when a run uploads what the copy shows
fx_pool_over() {
    SHARES+=(lloose)
    fx_files /mnt/labq/lloose loose 6
    zfs snapshot -r labq@lab-pool-old
    head -c 7000 /dev/urandom > /mnt/labq/lloose/loose-4.bin
    head -c 7000 /dev/urandom > /mnt/labq/lmedia/media-q-4.bin
}
ev_pool_over() {
    zfs send -R labq@lab-pool-old | zfs recv -u -o mountpoint=/mnt/labq labp/labq-old && zfs mount -O labp/labq-old && zfs mount -O labp/labq-old/lmedia
}

story_text() {
    case $1 in
        control)   echo "no event: everything green, every state kept" ;;
        key)       echo "the encryption key of labp/ldocs/vault (a child of share ldocs) unloaded" ;;
        export)    echo "zpool export labq (holds half of share lmedia)" ;;
        disk)      echo "array disk disk9 (half of share larr) unmounted" ;;
        copy-away) echo "a zfs send -R copy of share ldata left unmounted on labq with the original's mount point" ;;
        copy-over) echo "a stale copy of share ldata (older than the last run) mounted at its place, on top" ;;
        mover)     echo "the mover stopped half-way: half of share lmov moved from pool labp to array disk disk9" ;;
        newserver) echo "settings and data folder on a new server: pools labp, labq, disk9 new and empty, same names (the place came along)" ;;
        split-rule) echo "share lmedia split over labp and labq (a child dataset), a folder named labq left out by the rule /labq/" ;;
        flash-gz)  echo "the flash as an archive in the place (no file of Tower's flash in it), a rule for all *.gz" ;;
        pool-over) echo "an older recursive copy of pool labq (share lloose in its root, half of lmedia) mounted at /mnt/labq, on top" ;;
    esac
}

story() {       # story <version> <name>
    local v=$1 st=$2 prefix s i
    ENG=$LAB/eng/$v; [[ -f $ENG/backup/backup.sh ]] || die "no engine $ENG"
    OUT=$LAB/out/$v/$st; STORY_NOW=$st; SHARES=("${SHARES0[@]}")
    [[ -e $OUT ]] && mv "$OUT" "$OUT.before-$(date +%H%M%S)"
    mkdir -p "$OUT"; : > "$OUT/red"; : > "$OUT/judged"
    DATA=$LAB/data/$v-$st-$(date +%H%M%S); mkdir -m 700 -p "$DATA"
    RUN_N=0
    say "=== $v / $st: $(story_text "$st")"
    pools_clear
    fixture
    shares_cfg                                   # a share the story added (fx_<story>) gets its config too
    prefix="$v/$st-$(date +%Y%m%d-%H%M%S)/"
    repo_new "$prefix"; echo "$prefix" > "$OUT/repo"
    eng setup.sh --plan > "$OUT/setup-plan.out" 2>&1 || die "setup --plan failed (see $OUT/setup-plan.out)"
    decisions "$DATA/state/setup-plan.json" > "$OUT/decisions.json" || die "no decisions"
    eng setup.sh --apply="$OUT/decisions.json" > "$OUT/setup-apply.out" 2>&1
    [[ $(jq -r .result "$DATA/state/setup-status.json") == ok ]] || die "setup --apply: $(jq -r .result "$DATA/state/setup-status.json") (see $OUT/setup-apply.out)"
    cp "$DATA/settings.ini" "$OUT/settings.ini"
    truth_take
    run_one before
    for s in "${SHARES[@]}"; do cp "$OUT/run1-before/k-$s" "$OUT/pre-$s"; done
    say "event: $(story_text "$st")"
    "ev_${st//-/_}" > "$OUT/event.out" 2>&1 || { say "the event failed: $(tail -3 "$OUT/event.out")"; echo "EVENT failed" >> "$OUT/red"; }
    [[ $st == mover ]] && : # the truth stays: the same files, now on two bases
    for (( i = 1; i <= RUNS_AFTER; i++ )); do run_one "after$i"; done
    verdict "$v" "$st"
    story_undo "$st"
}
story_undo() {
    case $1 in
        key) zfs load-key labp/ldocs/vault 2>/dev/null; zfs mount labp/ldocs/vault 2>/dev/null ;;
        disk) zfs mount disk9 2>/dev/null; zfs mount disk9/larr 2>/dev/null ;;
        copy-over) zfs unmount labq/ldata-old 2>/dev/null ;;
        pool-over) zfs unmount labp/labq-old/lmedia 2>/dev/null; zfs unmount labp/labq-old 2>/dev/null ;;
        newserver) local p; for p in labp labq disk9; do pool_away "$p"; lab_rm "$LAB/img/$p.img"; mv "$LAB/img/$p-old.img" "$LAB/img/$p.img"; done ;;
    esac
    pools_clear
    eng backup.sh --unmount > "$OUT/unmount.out" 2>&1
}
verdict() {
    local v=$1 st=$2 line
    if [[ -s $OUT/red ]]; then line="red	$(sort -u "$OUT/red" | head -3 | tr '\n' ';')"
    else line="green	$(awk '{print $1, $5, $6, $7, $8}' "$OUT/judged" | tail -${#SHARES[@]} | tr '\n' ';')"; fi
    printf '%s\t%s\t%s\n' "$st" "$v" "$line" | tee "$OUT/verdict" >&2
    say "VERDICT $v $st: ${line%%	*}"
}

table() {
    local v st
    for st in "${STORIES[@]}"; do for v in "$LAB"/out/*/; do v=${v%/}; v=${v##*/}
        [[ -f $LAB/out/$v/$st/verdict ]] && cat "$LAB/out/$v/$st/verdict"
    done; done
}

clean() {
    pools_clear
    docker inspect "$KC" >/dev/null 2>&1 && docker stop "$KC" >/dev/null
    rmdir /run/uso-lab-stage 2>/dev/null
    say "clean: lab pools exported, images removed, $KC stopped"
}

case ${1:-} in
    run)
        guard_host; [[ -n ${2:-} && -n ${3:-} ]] || die "run <version> <story|all>"
        mkdir -p "$LAB/out"; notify_stub; shares_cfg; k_container
        if [[ $3 == all ]]; then for st in "${STORIES[@]}"; do story "$2" "$st"; done
        else story "$2" "$3"; fi
        OUT=$LAB/out; table ;;
    stories) for st in "${STORIES[@]}"; do printf '%-10s %s\n' "$st" "$(story_text "$st")"; done ;;
    table) table ;;
    clean) guard_host; OUT=$LAB/out; clean ;;
    plan)   # plan <version>: the fixture and the setup's plan only (to look at the decisions), then cleared
        guard_host; mkdir -p "$LAB/out/plan"; OUT=$LAB/out/plan; ENG=$LAB/eng/$2
        DATA=$LAB/data/plan-$(date +%H%M%S); mkdir -m 700 -p "$DATA"
        shares_cfg; pools_clear; fixture; eng setup.sh --plan > "$OUT/setup-plan.out" 2>&1
        cp "$DATA/state/setup-plan.json" "$OUT/"; decisions "$OUT/setup-plan.json" > "$OUT/decisions.json"; pools_clear ;;
    *) sed -n '2,12p' "$0"; exit 2 ;;
esac
