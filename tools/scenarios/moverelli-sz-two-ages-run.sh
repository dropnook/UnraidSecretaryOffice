#!/bin/bash
# Wish 24 (2.0.3): two ages by size and what always stays, for real. A folder of uso-yes on the pool, all through her own
# «save»: from 100 MB on large, 7 days; below it small, 30 days; *.srt and cover.jpg always stay. Below her limit (none for
# this share): her dry run names and her real run moves exactly the small ones of 40 days and the large ones of 10 — the
# small ones of 10 days, the large one of today, SPUR.SRT and Cover.JPG of 40 days stay on the pool; every reason in her status
# is the right one. Then Unraid's own move program gets what stayed, as Unraid's mover hands it over (it knows none of her
# rules): each file on the array once, whole, no .partial, none left on both sides. Pre-release (~3 min).
. "$(dirname "$0")/lib.sh"
scenario_begin moverelli-sz-two-ages-run
needs tower
cell() { local n=$1 ok=$2; shift 2; _row cell "$n" "$( ((ok)) && echo green || echo red)" "$*"; say "cell $n: $( ((ok)) && echo ok || echo RED) — $*"; }
fresh_beat() { local t; t=$(_sc_now); ask moverelli.refresh '{}' 60 >/dev/null
    wait_for 45 "a heartbeat after the files were written" bash -c "(( \$(stat -c %Y $RUN/agent.json) >= $t ))"; }
F=uso-yes/uso-wip-m-sz1
_st_mv_configured || _row state moverelli red "Ms. Moverelli isn't set up (the base)"
put_files SZ1 cache $F 2 --age 40d --name small40.bin && put_files SZ1 cache $F 2 --age 10d --name small10.bin \
    && put_files SZ1 cache $F 2 --size 200M --age 10d --name large10.bin && put_files SZ1 cache $F 1 --size 200M --name large0.bin \
    && put_files SZ1 cache $F 1 --age 40d --name SPUR.SRT && put_files SZ1 cache $F 1 --age 40d --name Cover.JPG \
    || _row state put_files red "the files could not be written"
undo_push files_unput SZ1
undo_push bash -c 'rm -rf /mnt/*/uso-yes/uso-wip-m-sz1'
fresh_beat
mv_settings_note SZ1 || _row state settings red "her settings could not be read"
undo_push mv_settings_back SZ1
set=$(jq -c '.global.keep_ext = ["*.srt"] | .global.keep_names = ["cover.jpg"]
    | .shares["uso-yes"] = {skip: false, min_age: 30, move_when_used_above: 0, files: [], patterns: [],
        age_by_size: true, size_limit: 100000000, min_age_small: 30, min_age_large: 7}' "$KEEP_STASH/SZ1/moverelli.settings")
touch "$KEEP/.mv-touched"
mv_settings_save "$set" || _row state MV-SETUP red "her save was refused: $(ask_last '.error')"
track_share uso-yes
fresh_beat
sum() { find /mnt/{cache,disk*}/$F -type f -exec sha256sum {} + 2>/dev/null | sed -E 's# .*/# #' | sort; }
on() { find /mnt/$1/$F -type f -printf '%f\n' 2>/dev/null | sort | paste -sd' ' -; }
arr() { find /mnt/disk*/$F -type f -printf '%f\n' 2>/dev/null | sort | paste -sd' ' -; }
before=$(sum)
want='large10-0001.bin large10-0002.bin small40-0001.bin small40-0002.bin' rest='Cover.JPG SPUR.SRT large0.bin small10-0001.bin small10-0002.bin'
snap_before
l0=$(wc -l <"$D/moverelli/smart_mover.log" 2>/dev/null || echo 0)
flow MV-DRY
dry=$(tail -n +"$((l0 + 1))" "$D/moverelli/smart_mover.log" | sed -n "s#^\[DRY-RUN\].*/$F/##p" | sort | paste -sd' ' -)
[[ $dry == "$want" ]] && cell dry 1 "the dry run names exactly: $dry" || cell dry 0 "the dry run names «$dry», not «$want»"
flow MV-RUN
[[ $(arr) == "$want" && $(on cache) == "$rest" ]] && cell moved 1 "on the array: $want; stayed: $rest" || cell moved 0 "on the array «$(arr)», on the pool «$(on cache)»"
why=$(jq -r --arg f "$F/" '[.recent[]? | select(.name | startswith($f)) | (.name | split("/") | last) + "=" + (.why // "none")] | sort | join(" ")' "$D/moverelli/status.json" 2>/dev/null)
[[ $why == 'large10-0001.bin=large:7 large10-0002.bin=large:7 small40-0001.bin=small:30 small40-0002.bin=small:30' ]] && cell why 1 "$why" || cell why 0 "her status says «$why»"
# Unraid's own move program over the rest, as Unraid's mover hands it over
find /mnt/cache/$F -depth | /usr/libexec/unraid/move >"$KEEP/unraid-move.log" 2>&1; evidence "$KEEP/unraid-move.log" >/dev/null
sync
[[ $(sum) == "$before" && -z $(on cache) ]] && cell unraid-after 1 "Unraid's move program took the rest: all 9 files once, whole, none left on the pool" \
    || cell unraid-after 0 "after Unraid's move program: pool «$(on cache)», array «$(arr)»"
p=$(find /mnt/{cache,disk*}/uso-yes -name '*.partial' 2>/dev/null | paste -sd' ' -)
[[ -z $p ]] && cell no-partial 1 "no half-moved file" || cell no-partial 0 "left half-moved: $p"
allow INV-COUNTS "Unraid's move program moved the rest of the folder after her run — not hers"
check standard
scenario_end
