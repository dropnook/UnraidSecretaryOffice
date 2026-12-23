#!/bin/bash
# Jack Streamer's «theme.mp3 stays on the pool» (nightly; 2026-10-29, the owner: «muss wirklich gut durchgetestet
# sein»), for real on USOTest3VM: a throwaway share uso-wip-jt-media («Cache: yes» on cache) with three home films and
# one home series, each with its theme.mp3, all on the array disks; one film on deck. His media server is a stand-in on
# 127.0.0.1 (its users, the film on deck, its library — Emby's answers, no real Emby asked), his settings saved as his
# page saves them with the switch on; Ms. Moverelli set up for the share with age 0 (she would move everything of it)
# and his list in her ini. Since 2026-12-05 his step of the joint run is back → theme.mp3 → fill (before: the theme.mp3
# after the fill, and only down to his minimum free space / her limit X — a user's pool held at X got 1053, 177, 34 per
# run, 2154 waiting); they wait only below the emergency floor min(min_free_percent, 10) % free (10: Unraid's ~10 %
# appdata ⟦Minimum free space⟧), told once to Unraid's notifications (themes-floor.json in his data folder). Cells:
#   whats-next-says     «What's next» (report) says beforehand how many folders the first collection reads; nothing moves
#   first-collect       his first real run (the joint run) — with the pool «beyond his limit» (beyond-limit): the four
#                       themes on the pool, none left on the array; status: the first collection, 4 looked at, 4 fetched,
#                       from the disks they lay on
#   beyond-limit        that run with his minimum free space 99 % (her X off for it: an X of hers would override his
#                       minimum with 100 − X — the user's case, the pool held at the limit): the fill takes nothing (the
#                       film on deck «[SKIP: Freiplatz]», not on the pool), the theme.mp3 all the same, BEFORE the fill
#                       in his log; no theme waits at the floor (status themes.floor 0), no themes-floor.json, no
#                       «pool almost full» notification (the pool is far above the 10 % floor)
#   list-section        his list: the themes in their own section (exactly the four)
#   page-says           his page's state: «4 themes on the pool» (his list's section), MediaCache's state the same
#   moverelli-leaves    her part of the next joint run (age 0: it would move everything) moves the share's control file
#                       to the array and leaves every theme on the pool (his step — back, themes, fill — comes after
#                       her part: the first run brought them only then)
#   second-new-only     a new film with its theme in the library: the next real run looks only at it and fetches it
#   film-and-theme      the film on deck on the pool now (his fill, his minimum back to what it was, her X 80 again),
#                       its theme.mp3 not among the film's files
#   (the floor pass, btrfs pool only: the pool filled with a throwaway file — fallocate, nothing written — in a second
#   share uso-wip-jt-fill, «Cache: only»: nobody moves it; her X off for the pass: at ~92 % her X 80 would move the
#   server's other shares and say «target missed»; appdata's ⟦Minimum free space⟧ 0 meanwhile, put back exactly; the
#   stand-in from now on names the theme songs — Emby's HasThemeSong)
#   floor-new-title     the pool at ~8 % free (below the floor before any look) and a new title the server names: a real
#                       run reads no disk («keine Disk angeschaut, 1 theme.mp3 warten weiter»), counts it all the same —
#                       status themes.floor 1, themes-floor.json there, told exactly ONCE: one decision of the Team
#                       Lead's notification centre (sent — or collected for a summary when his flood cap is reached by
#                       earlier runs that hour), Unraid's notifications exactly the sent one
#   floor-waits         the pool at ~10.3 % free, a new title whose theme.mp3 is 2 GiB (fallocate on disk2): fetched it
#                       would leave < 10 % — it waits («[theme.mp3 WARTET: Pool fast voll] … Notreserve 10 %»), the
#                       small one of floor-new-title is fetched now; themes.floor 1
#   floor-no-look       the pool at ~8 % again: the next real run reads no disk, the waiting title's state untouched (its
#                       look time the same), themes.floor 1, the 2 GiB theme still only on the array
#   floor-told-once     those two runs make no second notification; themes-floor.json kept
#   floor-cleared       the filler removed: the next real run fetches the waiting theme.mp3, themes-floor.json gone,
#                       status themes.floor 0
#   sz-her-part         (2.0.3, Ms. Moverelli's ages by size — the owner: «darf natürlich nicht kompromittiert werden») small
#                       files 0 days, large never, the pool over her X, «Always leave on the pool» empty: her part alone
#                       (job moverelli run --night) takes our small file at once and our large ones until X is reached — every
#                       theme.mp3 and the film on deck stay
#   sz-joint            the same in the joint run
#   sz-keep-counts      mp3 and theme.mp3 in «Always leave on the pool»: his bytes are his as before, only our own mp3 counts as
#                       kept — nothing twice; size, used and the sum of the parts the same
#   themes-off          his switch off, the field still naming theme.mp3: he gives them back as ever (the one beside the film he
#                       keeps on the pool stays with its film, on his list as one of its files); our own mp3 stays
#   letgo-back          his let-go with «bring the films back»: every theme and the film back on the array, the section gone
#   not-disk34          nothing of the share ever on disk3/disk4 (the share's ⟦Included disk(s)⟧ disk1,disk2)
# Everything made here goes at the end (the shares, their files, the filler first, the stand-in, his hire — the let-go's
# «Let go» itself, the Team Lead's fire, is the undo's —, her settings as they were).
# On test3 never its disk3/disk4: every file here lies on disk1/disk2 (Tower, since 2.0.3: a ZFS pool — without the floor pass).
# ~1 min without the floor pass (52 s on test3, 2026-10-30).
. "$(dirname "$0")/lib.sh"
scenario_begin jack-jk-themes-collect-run
needs any docker
S=uso-wip-jt-media
SF=uso-wip-jt-fill
FM=Familienfilme SR=Familienserien
PORT=18197          # (not 18097: since 2026-12 test3's base has a container jl-emby published there)
KEY=uso0standin0key0jt
LIB=$KEEP/standin-library.json
ok=1
cell() { h_cell "$@"; }
has jack && { _row state JACK red "Jack Streamer is hired already (the base has him not)"; scenario_end; }

# --------------------------------------------------------------------------------------------------- the share and files
jt_drop() {
    local r s=${1:-$S}
    for r in /mnt/*/"$s"; do [[ -d $r && ! -L $r && $r != /mnt/user*/* ]] && find "$r" -mindepth 1 -delete; done
    share_exists "$s" && { share_remove "$s" || { sleep 3; share_remove "$s"; }; }
    # (a ZFS pool: the share's own dataset, empty by now — exactly it, never anything below it)
    [[ $s == uso-wip-jt-* ]] && zfs list -H -o name "cache/$s" >/dev/null 2>&1 && zfs destroy "cache/$s"
    rm -f "/boot/config/shares/$s.cfg"
    ! ls -d /mnt/*/"$s" >/dev/null 2>&1 || { say "jt_drop: left: $(ls -d /mnt/*/"$s" | tr '\n' ' ')"; return 1; }
}
undo_push jt_drop
share_make "$S" yes cache || { _row state share_make red "Unraid's «Add Share» made no $S"; scenario_end; }
# ⟦Included disk(s)⟧ disk1,disk2: whatever goes back to the array (her moves, his give-back, the let-go — all through
# Unraid's move) never lands on test3's disk3/disk4 (two real 16 TB disks; 2026-12-05: the control file and a given-back
# film went to disk3 by the allocator before this)
share_apply "$S" shareInclude=disk1,disk2 || { _row state share_include red "$S not limited to disk1,disk2"; jt_drop; scenario_end; }
# the floor pass's share for the filler: «Cache: only» — neither Unraid's mover nor Ms. Moverelli ever moves it (btrfs
# pool only: fallocate reserves the room at once, nothing written; a ZFS pool has no fallocate)
FLOOR=0
if [[ $(stat -f -c %T /mnt/cache 2>/dev/null) == btrfs ]]; then
    undo_push jt_drop "$SF"
    share_make "$SF" only cache && mkdir -p "/mnt/cache/$SF" && FLOOR=1 || { _row state share_make red "Unraid's «Add Share» made no $SF"; ok=0; }
else
    h_info floor "the pool isn't btrfs ($(stat -f -c %T /mnt/cache 2>/dev/null)): no filler, the floor cells left out"
fi
# put <disk> <rel> <KiB>: a file of the share on that disk (Unraid's owner and mode)
put() {
    local f=/mnt/$1/$S/$2
    mkdir -p "$(dirname "$f")" && head -c "$(($3 * 1024))" /dev/urandom >"$f" && chown -R nobody:users "/mnt/$1/$S" && chmod 666 "$f"
}
F1="Sommerfest 2019" F2="Opas Geburtstag" F3="Zeltlager 2021" SE=Kinderzimmertheater FN="Herbstwanderung 2026"
FB="Gartenfest 2026" FC="Laternenumzug 2026"
put disk1 "$FM/$F1/$F1.mkv" 2048 && put disk1 "$FM/$F1/theme.mp3" 96 \
    && put disk2 "$FM/$F2/$F2.mkv" 1024 && put disk2 "$FM/$F2/theme.mp3" 64 \
    && put disk1 "$FM/$F3/$F3.mkv" 1024 && put disk1 "$FM/$F3/theme.mp3" 80 \
    && put disk2 "$SR/$SE/Season 01/$SE S01E01.mkv" 1024 && put disk2 "$SR/$SE/theme.mp3" 112 \
    || { _row state files red "the share's files could not be written"; scenario_end; }
THEMES=("$FM/$F1/theme.mp3" "$FM/$F2/theme.mp3" "$FM/$F3/theme.mp3" "$SR/$SE/theme.mp3")
# the share's root on the pool there (empty) from the start: Unraid and her run leave it when everything moved off
# (on a ZFS pool a dataset of its own, as Unraid makes it: her page counts a plain folder as never moving)
if [[ $(stat -f -c %T /mnt/cache 2>/dev/null) == zfs && ! -d /mnt/cache/$S ]]; then zfs create "cache/$S" && chmod 777 "/mnt/cache/$S" || ok=0; fi
mkdir -p "/mnt/cache/$S" && chown nobody:users "/mnt/cache/$S" || ok=0

# ------------------------------------------------------------------------------------------- the stand-in media server
dc() { date -u -d "@$1" +%Y-%m-%dT%H:%M:%S.0000000Z; }
old=$(dc $(( $(date +%s) - 30 * 86400 )))
movie() { jq -nc --arg id "$1" --arg n "$2" --arg dc "$3" '{Type: "Movie", Id: $id, Name: $n, Path: "/media/movies/\($n)/\($n).mkv", DateCreated: $dc, LocationType: "FileSystem"}'; }
jq -n --argjson a "$(movie m1 "$F1" "$old")" --argjson b "$(movie m2 "$F2" "$old")" --argjson c "$(movie m3 "$F3" "$old")" --arg se "$SE" --arg dc "$old" \
    '{users: [{Id: "u1", Name: "Oma Gerda"}], resume: {u1: [$a]},
      library: [$a, $b, $c, {Type: "Series", Id: "s1", Name: $se, Path: "/media/tv/\($se)", DateCreated: $dc, LocationType: "FileSystem"}]}' >"$LIB"
lib_add() { jq --argjson n "$(movie "$1" "$2" "$(dc "$(date +%s)")")" '.library += [$n]' "$LIB" >"$LIB.new" && mv "$LIB.new" "$LIB"; }
# lib_named: from now on the stand-in names every title as having a theme song (each has its theme.mp3) — HasThemeSong
lib_named() { jq '.theme_filter = true | .library |= map(.theme = true)' "$LIB" >"$LIB.new" && mv "$LIB.new" "$LIB"; }
cat >"$KEEP/standin.php" <<'PHP'
<?php
// the stand-in media server (php -S): Emby's answers from the library file STANDIN_LIB; every request noted in <file>.asked
$lib = json_decode((string) file_get_contents((string) getenv('STANDIN_LIB')), true);
$uri = (string) $_SERVER['REQUEST_URI'];
$path = (string) parse_url($uri, PHP_URL_PATH);
parse_str((string) parse_url($uri, PHP_URL_QUERY), $q);
$parts = array_values(array_filter(explode('/', $path), 'strlen'));
if ($path === '/Users') {
    $body = $lib['users'];
} elseif ($path === '/Sessions') {
    $body = [];
} elseif ($path === '/System/Info') {
    $body = ['ServerName' => 'Emby', 'Version' => '4.8.0.0', 'Id' => 'standin'];
} elseif (count($parts) === 4 && $parts[0] === 'Users' && array_slice($parts, 2) === ['Items', 'Resume']) {
    $body = ['Items' => ($q['IncludeItemTypes'] ?? '') === 'Movie' ? ($lib['resume'][$parts[1]] ?? []) : []];
} elseif ($path === '/Items' && ($q['IncludeItemTypes'] ?? '') === 'Movie,Series') {
    $items = $lib['library'];
    // the server's word on theme songs (HasThemeSong=true|false: the titles whose `theme` is so) only once the scenario
    // turns it on (`theme_filter`) — before, the filter is ignored, as by a server that can't say
    if (!empty($lib['theme_filter']) && isset($q['HasThemeSong'])) {
        $want = $q['HasThemeSong'] === 'true';
        $items = array_values(array_filter($items, fn (array $i): bool => (bool) ($i['theme'] ?? false) === $want));
    }
    $items = array_map(function (array $i): array { unset($i['theme']); return $i; }, $items);
    $start = (int) ($q['StartIndex'] ?? 0);
    $limit = (int) ($q['Limit'] ?? 1000);
    $body = ['Items' => array_slice($items, $start, $limit), 'TotalRecordCount' => count($items)];
} else {
    $body = ['Items' => []];
}
header('Content-Type: application/json');
echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
file_put_contents(getenv('STANDIN_LIB') . '.asked', $uri . "\n", FILE_APPEND);
PHP
# (stopped by its own command line: its pid is setsid's child's, never the shell's)
jt_standin_stop() { pkill -f "[-]S 127.0.0.1:$PORT $KEEP/standin.php"; _st_until 10 bash -c "! pgrep -f '[-]S 127.0.0.1:$PORT $KEEP/standin.php'"; }
undo_push jt_standin_stop
(cd / && STANDIN_LIB=$LIB PHP_CLI_SERVER_WORKERS=4 exec setsid php -S "127.0.0.1:$PORT" "$KEEP/standin.php" </dev/null >"$KEEP/standin.err" 2>&1) &
wait_for 20 "the stand-in media server" curl -sf "http://127.0.0.1:$PORT/Users" || { _row state standin red "the stand-in didn't answer: $(cat "$KEEP/standin.err")"; scenario_end; }

# ----------------------------------------------------------------------- Ms. Moverelli set up, Jack Streamer hired on it
h_mv_set_up JT "rule=$S:0" || { _row state MV-SETUP red "her setup failed"; ok=0; }
jt_unhire() {
    has jack && { ask office.fire '{"desk":"jack"}' >/dev/null || return 1; }
    [[ -f $KEEP/mediacache.new ]] && rm -rf -- "$D/mediacache"
    return 0
}
[[ -d $D/mediacache ]] || touch "$KEEP/mediacache.new"
undo_push jt_unhire
ask office.hire '{"desks":["jack"]}' >/dev/null || { _row state JACK-HIRE red "his hire was refused: $(ask_last '.error')"; scenario_end; }
set=$(jq -nc --arg u "http://127.0.0.1:$PORT" --arg k "$KEY" --arg s "$S" --arg fm "$FM" --arg sr "$SR" --arg b "$ST_JACK_BUDGET" '{settings: {
    instances: [{url: $u, api_key: $k, type: "emby", servername: "Emby", path_mappings: {"/media/movies": "/mnt/user/\($s)/\($fm)", "/media/tv": "/mnt/user/\($s)/\($sr)"}}],
    libraries: [$fm, $sr], library_types: {($fm): "movies", ($sr): "tvshows"}, valid_users: [], user_budgets: {}, people: [],
    cache_path: "/mnt/cache", cache_budget: $b, themes: true}}')
JS=$D/mediacache/mediacache_settings.json
r=$(_st_ask_secret jack.save <<<"$set") || { _row state JACK-SAVE red "his save was refused: $(jq -c '.error' <<<"$r")"; scenario_end; }
[[ $(jq -r '.themes' "$JS") == true ]] || { _row state JACK-SAVE red "the switch isn't on in his settings"; ok=0; }
# his minimum free space as the save left it (MediaCache's default 20 when none): put back after the beyond-limit run
mf0=$(jq -r '.min_free_percent // 20' "$JS")
# jack_min <percent>: his setup saved again with that minimum free space (the page's field), checked in his settings
jack_min() {
    local r
    r=$(_st_ask_secret jack.save <<<"$(jq -c --argjson m "$1" '.settings.min_free_percent = $m' <<<"$set")") \
        || { say "jack_min $1: his save was refused: $(jq -c '.error' <<<"$r")"; return 1; }
    [[ $(jq -r '.min_free_percent' "$JS") == "$1" ]] || { say "jack_min $1: his settings say $(jq -r '.min_free_percent' "$JS")"; return 1; }
}
mv_settings_note JT || ok=0
mset=$(jq -c --arg s "$S" --arg l "$(_st_jack_list_user)" '.shares[$s].files = (((.shares[$s].files // []) + [$l]) | unique)' "$(_st_dir JT)/moverelli.settings")
rm -f "$(_st_dir JT)/moverelli.settings"        # only read here — her settings come back whole (h_mv_set_up's undo)
mv_settings_save "$mset" || { _row state MV-LIST red "her save with his list was refused: $(ask_last '.error')"; ok=0; }
# her limit X for a pass: 0 = off — then MediaCache is told his own minimum free space (poolLevelJack(): only an X > 0
# overrides it with 100 − X); mv_x_back: her settings exactly as saved above (INV-SETTINGS guards her ini)
mset=$(_mv_settings) || ok=0
mv_x() { mv_settings_save "$(jq -c --argjson x "$1" '.global.move_when_used_above = $x' <<<"$mset")" \
    && [[ $(_mv_settings | jq -r '.global.move_when_used_above') == "$1" ]] || { say "mv_x $1: her save didn't take it: $(ask_last '.error')"; return 1; }; }
mv_x_back() { mv_settings_save "$mset" || { say "mv_x_back: her save was refused: $(ask_last '.error')"; return 1; }; }
h_fresh_beat jack
((ok)) || { say "the state isn't there: no flow, no cells"; scenario_end; }
track_share "$S"
snap_before
L=$(_st_jack_list)
onpool() { local n=0 t; for t in "${THEMES[@]}"; do [[ -f /mnt/cache/$S/$t ]] && ((n++)); done; echo $n; }
onarray() { local n=0 t; for t in "${THEMES[@]}"; do ls /mnt/disk[0-9]*/"$S/$t" >/dev/null 2>&1 && ((n++)); done; echo $n; }
section() { [[ -f $L ]] && awk -v m='# USO themes' 'index($0, m) == 1 {on = 1; next} /^#/ {next} on && NF' "$L"; }
films() { [[ -f $L ]] && awk -v m='# USO themes' 'index($0, m) == 1 {exit} /^#/ {next} NF' "$L"; }
st=$D/mediacache/status.json
TF=$D/mediacache/themes-floor.json
_jack_done() { local f=$D/mediacache/office-run.json; [[ -f $f ]] && (( $(jq -r '.finished // 0' "$f") > 0 )) && (( $(jq -r '.started // 0' "$f") >= $1 )); }
# his log (MediaCache's own, appended): jl_mark before a run, jl_since <mark> its lines after
JL=$D/mediacache/logs/mediacache.log
jl_mark() { if [[ -f $JL ]]; then wc -l <"$JL"; else echo 0; fi; }
jl_since() { tail -n +"$(($1 + 1))" "$JL" 2>/dev/null; }
# Unraid's notifications «Jack Streamer: the pool is almost full» (the subject in every language of his), by file name
FLOOR_SUBJ=$(jq -r '."notify.themes_floor_subject" // empty' "$P"/desks/jack/lang/*.json 2>/dev/null | sort -u)
floor_notes() {
    local f s t
    for f in "$NOTIFY_DIR"/unread/*.notify "$NOTIFY_DIR"/archive/*.notify; do
        [[ -f $f ]] || continue
        s=$(_ini_value "$f" subject)
        while IFS= read -r t; do [[ -n $t && $s == *"$t" ]] && { basename "$f"; break; }; done <<<"$FLOOR_SUBJ"
    done | LC_ALL=C sort -u
}
floor_notes >"$KEEP/floor-notes-0.txt"
floor_new() { comm -13 "$KEEP/floor-notes-0.txt" <(floor_notes) | grep -c .; }
[[ -n $FLOOR_SUBJ ]] || say "no notify.themes_floor_subject in $P/desks/jack/lang — the notification count can't be right"
# the office's notification history (the centre: decided, not yet folded in, and folded in) — events themes_floor since the start
floor_events() {
    { cat "$RUN"/notify-in/*.json 2>/dev/null | jq -c --argjson t "$SC_START" 'select(.event == "themes_floor" and (.time // 0) >= $t) | {id, fate}'
      jq -c --argjson t "$SC_START" '.entries[]? | select(.event == "themes_floor" and .time >= $t) | {id, fate}' "$D/office/notify-log.json" 2>/dev/null; } | jq -sc 'unique_by(.id)'
}
# told: the centre's decisions to tell it (sent, or held/collected for a summary — its flood cap counts the whole hour, earlier
# scenarios' notifications of his too: 2026-12-05 a sixth of his within the hour went into a summary, «collected»); each one
# sent is one Unraid notification. floor_told_ok <n>: n decided, and Unraid's notifications exactly the sent ones of them
floor_told() { floor_events | jq '[.[] | select(.fate != "dropped" and .fate != "failed")] | length'; }
floor_told_ok() { [[ $(floor_told) == "$1" && $(floor_new) == "$(floor_events | jq '[.[] | select(.fate == "sent")] | length')" ]]; }
real_run() {   # <name>: one real run of his (the joint run), waited for; its status, the night and his log's lines kept
    local m
    m=$(jl_mark)
    minute_wait
    ask jack.start_run '{"mode":"run"}' >/dev/null && expect_ok jack.start_run \
        || { _row state "run-$1" red "his real run not started: $(ask_last '.error' | tr -d '\n')"; return 1; }
    wait_night 3600
    evidence "$D/moverelli/night.json" "night-$1.json" >/dev/null
    evidence "$st" "status-$1.json" >/dev/null
    jl_since "$m" >"$KEEP/log-$1.txt"
    evidence "$KEEP/log-$1.txt" >/dev/null
    say "his log, run $1 (theme.mp3 and free space): $(grep -E 'theme\.mp3|Freiplatz|Pool fast voll' "$KEEP/log-$1.txt" | cut -c1-300 | head -20 | paste -sd'|')"
}

# ------------------------------------------------------------------------------------------------- «What's next» first
t0=$(_sc_now)
ask jack.start_run '{"mode":"report"}' >/dev/null && expect_ok jack.start_run
wait_for 600 "his «What's next» to end" _jack_done "$t0"
evidence "$st" status-whats-next.json >/dev/null
w=$(jq -c '.themes // {}' "$st" 2>/dev/null)
[[ $(jq -r '[.on, .first, .to_look] | @tsv' <<<"$w") == $'true\ttrue\t4' && $(onarray) == 4 && $(onpool) == 0 ]] \
    && cell whats-next-says 1 "said beforehand: $w — nothing moved" || cell whats-next-says 0 "«What's next»: $w, themes on the array $(onarray)/4, on the pool $(onpool)"

# -------------------------------------------------------------- the first real run, the pool «beyond his limit»
# his minimum free space 99 %: the pool (~40 % used on test3) counts as below it — the fill stops at once, as on the user's
# server held at the limit; her X off for this run (her X would tell MediaCache 100 − X instead of his minimum)
mv_x 0 && jack_min 99 || { cell beyond-limit 0 "his minimum 99 % / her X off not saved"; ok=0; }
fr1=$(stat -f -c '%a %b' /mnt/cache | awk '{printf "%.1f", $1 * 100 / $2}')
real_run 1
[[ -f $L ]] && evidence "$L" list-run-1.txt >/dev/null
evidence "$D/mediacache/mediacache_themes.json" themes-state-1.json >/dev/null
s1=$(jq -c '.themes // {}' "$st" 2>/dev/null)
say "his last step's themes: $s1"
[[ $(onpool) == 4 && $(onarray) == 0 && $(jq -r '[.first, .looked, .fetched, (.disks | length)] | @tsv' <<<"$s1") == $'true\t4\t4\t2' ]] \
    && cell first-collect 1 "4 themes on the pool, none on the array; $s1" || cell first-collect 0 "on the pool $(onpool)/4, on the array $(onarray); status $s1"
film=/mnt/cache/$S/$FM/$F1/$F1.mkv
lg=$KEEP/log-1.txt
# the order in his step: the theme.mp3 line («… Titeln angeschaut, … geholt») before the fill's «[SKIP: Freiplatz]» of the film
nT=$(grep -n 'theme\.mp3: .* Titeln angeschaut' "$lg" | tail -1 | cut -d: -f1)
nS=$(grep -nF '[SKIP: Freiplatz]' "$lg" | grep -F "$F1.mkv" | grep -F 'Minimum 99 %' | tail -1 | cut -d: -f1)
fl1=$(jq -r '.floor // "none"' <<<"$s1")
n1="$(floor_new)/$(floor_told)"
[[ $(onpool) == 4 && $(onarray) == 0 && ! -f $film && -n $nT && -n $nS ]] && ((nT < nS)) && [[ $fl1 == 0 && ! -f $TF && $n1 == 0/0 ]] \
    && cell beyond-limit 1 "pool ${fr1} % free, his minimum 99 %: the film on deck «[SKIP: Freiplatz]» (line $nS), not on the pool; the four themes on the pool all the same, fetched before the fill (line $nT); themes.floor 0, no themes-floor.json, no «pool almost full» notification" \
    || cell beyond-limit 0 "pool ${fr1} % free; themes on the pool $(onpool)/4, on the array $(onarray); film on the pool: $([[ -f $film ]] && echo yes || echo no); themes line ${nT:-none}, film's SKIP line ${nS:-none}; themes.floor $fl1; themes-floor.json: $([[ -f $TF ]] && echo there || echo no); floor notifications (Unraid/decided) $n1"
want=$(for t in "${THEMES[@]}"; do echo "/mnt/cache/$S/$t"; done | sort)
got=$(section | sort)
[[ $got == "$want" ]] && cell list-section 1 "the section holds exactly the four themes" || cell list-section 0 "section: $(paste -sd' ' <<<"$got" | head -c 500)"
h_info night-1 "steps $(jq -c '[.steps[]? | {who, phase, result}]' "$D/moverelli/night.json" 2>/dev/null)"
ask jack.refresh '{}' 120 >/dev/null
pg=$(jq -c '{list: .cache.themes, state: .themes}' "$D/jack.json" 2>/dev/null)
[[ $(jq -r '[.list.files, .state.files, .state.on, .state.first] | @tsv' <<<"$pg") == $'4\t4\ttrue\tfalse' ]] \
    && cell page-says 1 "his page's state: $pg" || cell page-says 0 "his page's state: $pg"
# his minimum and her X as they were
jack_min "$mf0" && mv_x_back || { say "his minimum / her X not put back"; ok=0; }

# ------------------------------------------------------------------------- a new title: the next run looks only at it
# her control: a file of the share on the pool no list names — her part (age 0) must move it to the array
put disk1 "$FM/$FN/$FN.mkv" 512 && put disk1 "$FM/$FN/theme.mp3" 72 && put cache "uso-wip-jt-control/control-2.bin" 16 || ok=0
THEMES+=("$FM/$FN/theme.mp3")
lib_add m4 "$FN"
: >"$LIB.asked"
real_run 2
evidence "$LIB.asked" standin-asked-run-2.txt >/dev/null
s2=$(jq -c '.themes // {}' "$st" 2>/dev/null)
steps=$(jq -c '[.steps[]? | {who, phase, result}]' "$D/moverelli/night.json" 2>/dev/null)
ctl_array=$(ls /mnt/disk[0-9]*/"$S"/uso-wip-jt-control/control-2.bin 2>/dev/null | head -1)
old4=0; for t in "${THEMES[@]:0:4}"; do [[ -f /mnt/cache/$S/$t ]] && ((old4++)); done
[[ -n $ctl_array && ! -f /mnt/cache/$S/uso-wip-jt-control/control-2.bin && $old4 == 4 ]] \
    && cell moverelli-leaves 1 "her part moved the control file to $(cut -d/ -f3 <<<"$ctl_array") and left the four themes on the pool; steps $steps" \
    || cell moverelli-leaves 0 "control on the array: ${ctl_array:-no}; of the four themes on the pool $old4; steps $steps"
n2=$(section | grep -c .)
[[ $(jq -r '[.first, .to_look, .looked, .fetched] | @tsv' <<<"$s2") == $'false\t1\t1\t1' && $(onpool) == 5 && $(onarray) == 0 && $n2 == 5 ]] \
    && cell second-new-only 1 "only the new title looked at and fetched: $s2; 5 in the section" \
    || cell second-new-only 0 "status $s2; on the pool $(onpool)/5, on the array $(onarray); section $n2"
films >"$KEEP/films.txt"
[[ -f $film ]] && grep -qxF "$film" "$KEEP/films.txt" && ! grep -q 'theme\.mp3$' "$KEEP/films.txt" \
    && cell film-and-theme 1 "the film on deck on the pool and on his list; no theme.mp3 among the films' entries" \
    || cell film-and-theme 0 "film on the pool: $([[ -f $film ]] && echo yes || echo no); films' entries: $(paste -sd' ' "$KEEP/films.txt" | head -c 400)"

# ------------------------------------------------------------- Ms. Moverelli's ages by size (2.0.3) never take his themes
C=uso-wip-jt-control
# the pool used, and used + available, in bytes, as she counts them
pool_bytes() { local r; if r=$(zfs list -Hp -o used,avail cache 2>/dev/null) && [[ -n $r ]]; then awk '{printf "%.0f %.0f", $1, $1 + $2}' <<<"$r"
    else df -B1 --output=used,avail /mnt/cache | awk 'NR == 2 {printf "%.0f %.0f", $1, $1 + $2}'; fi; }
# only this share may give room: every other one has a limit of its own of 0 — X just below what the pool uses (1.2 GB and up to
# one percent more to go; five files of 1 GiB of ours are more than that on a pool of up to 400 GB)
sz_rules() { # <x> <keep_ext json> <keep_names json>
    jq -c --arg s "$S" --argjson x "$1" --argjson e "$2" --argjson n "$3" --argjson all "$(jq -c '[.shares[]? | select(.mode == "yes") | .share]' "$D/moverelli.json")" '
        .global.move_when_used_above = $x | .global.keep_ext = $e | .global.keep_names = $n
        | reduce ($all[] | select(. != $s)) as $o (.; .shares[$o] = ((.shares[$o] // {skip: false, min_age: null, files: [], patterns: []}) + {move_when_used_above: 0}))
        | .shares[$s] += {min_age: null, move_when_used_above: null, age_by_size: true, size_limit: 100000000, min_age_small: 0, min_age_large: "never"}' <<<"$mset"; }
sz_ours() { # <n> — five large files and a small one of ours, made after the themes: the themes are the oldest of the share
    local i; mkdir -p "/mnt/cache/$S/$C" || return 1
    for i in 1 2 3 4 5; do head -c 1G /dev/urandom >"/mnt/cache/$S/$C/large-$1-$i.bin" || return 1; done
    head -c 20K /dev/urandom >"/mnt/cache/$S/$C/small-$1.txt"; chown -R nobody:users "/mnt/cache/$S/$C"; sync; sleep 6; }
sz_x() { local u a; read -r u a <<<"$(pool_bytes)"; echo $(( (u - 1200000000) * 100 / a + 1 )); }     # (her own run: to below X)
sz_pct() { local u a; read -r u a <<<"$(pool_bytes)"; echo $(( (u * 100 + a - 1) / a )); }
sz_large() { find "/mnt/cache/$S/$C" -name 'large-*' 2>/dev/null | wc -l; }
sz_look() { # <cell> <n> <x> <pool before> <large ones of ours before>
    local l; l=$(sz_large)
    [[ $(onpool) == "${#THEMES[@]}" && $(onarray) == 0 && -f $film && ! -e /mnt/cache/$S/$C/small-$2.txt && -n $(ls /mnt/disk[0-9]*/"$S/$C/small-$2.txt" 2>/dev/null) ]] && ((l < $5)) \
        && cell "$1" 1 "X $3 %, the pool $4 % → $(sz_pct) %: all ${#THEMES[@]} theme.mp3 and the film on the pool; of ours the small one and $(($5 - l)) of $5 large ones went" \
        || cell "$1" 0 "X $3 %, the pool $4 % → $(sz_pct) %: themes on the pool $(onpool)/${#THEMES[@]}, on the array $(onarray); film on the pool $([[ -f $film ]] && echo yes || echo no); ours left on the pool: $(ls "/mnt/cache/$S/$C" 2>/dev/null | paste -sd' ')"; }
if sz_ours a && x=$(sz_x) && mv_settings_save "$(sz_rules "$x" '[]' '[]')"; then
    p0=$(sz_pct) n0=$(sz_large)
    # her part alone, as the joint run starts it (his switch, his list and his hire as they are)
    minute_wait
    php "$P/agent/agent.php" job moverelli run --night >"$KEEP/sz-her-part.txt" 2>&1; evidence "$KEEP/sz-her-part.txt" >/dev/null
    evidence "$D/moverelli/status.json" status-sz-her-part.json >/dev/null
    sz_look sz-her-part a "$x" "$p0" "$n0"
else cell sz-her-part 0 "our files or her settings not there: $(ask_last '.error')"; fi
# (the joint run: to X, not below it)
if sz_ours b && x=$(( $(sz_x) - 1 )) && mv_settings_save "$(sz_rules "$x" '[]' '[]')"; then
    p0=$(sz_pct) n0=$(sz_large)
    real_run SZ
    evidence "$D/moverelli/status.json" status-sz-joint.json >/dev/null
    sz_look sz-joint b "$x" "$p0" "$n0"
else cell sz-joint 0 "our files or her settings not there: $(ask_last '.error')"; fi
# the field names his themes too: counted once, as his
lv() { ask moverelli.refresh '{}' 120 >/dev/null; jq -c '.levels.cache | {size, used, nm, others, jack, kept, kept_unknown}' "$D/moverelli.json" 2>/dev/null; }
x=$(sz_x)
head -c 1M /dev/urandom >"/mnt/cache/$S/$C/ours.mp3" && chown nobody:users "/mnt/cache/$S/$C/ours.mp3"; sync; sleep 6
mv_settings_save "$(sz_rules "$x" '[]' '[]')" || ok=0
la=$(lv)
mv_settings_save "$(sz_rules "$x" '["mp3"]' '["theme.mp3"]')" || ok=0
lv >/dev/null
lb=null; for _ in 1 2 3 4 5 6 7 8 9 10; do sleep 3; lb=$(lv); [[ $(jq -r '.kept_unknown' <<<"$lb") == false ]] && break; done
jq -en --argjson a "$la" --argjson b "$lb" '$a.jack > 0 and $a.jack == $b.jack and $b.kept_unknown == false and $b.kept > 900000 and $b.kept < 1200000
    and (($a.others - $b.others) - $b.kept | fabs) < 300000 and (($b.nm + $b.others + $b.jack) - $b.used | fabs) < 2' >/dev/null \
    && cell sz-keep-counts 1 "without the field $la; with mp3 and theme.mp3 in it $lb" || cell sz-keep-counts 0 "without the field $la; with it $lb"
mv_x_back || ok=0

# ------------------------------------------------------------------- the emergency floor, for real (btrfs pool only)
FILL=/mnt/cache/$SF/.filler
pool_free() { stat -f -c '%a %b' /mnt/cache | awk '{printf "%.2f", $1 * 100 / $2}'; }
# fill_to <percent free>: the filler grown or shrunk (fallocate / truncate: no data written) until the pool has that much
# free (±0.1); never below 2 % (Docker's appdata lies on that pool) — below it the filler goes at once
fill_to() {
    local want=$1 i a b bs cur tgt new
    awk -v w="$want" 'BEGIN {exit !(w >= 2.5)}' || { say "fill_to: $want % is too little"; return 1; }
    for i in 1 2 3 4 5 6; do
        read -r a b bs < <(stat -f -c '%a %b %S' /mnt/cache)
        cur=$(stat -c %s "$FILL" 2>/dev/null || echo 0)
        tgt=$(awk -v b="$b" -v bs="$bs" -v w="$want" 'BEGIN {printf "%.0f", b * bs * w / 100}')
        new=$(( (cur + a * bs - tgt) / 1048576 * 1048576 ))
        ((new > 0)) || { say "fill_to: the pool has less than $want % free without a filler"; return 1; }
        if ((new > cur)); then fallocate -l "$new" "$FILL" || return 1; else truncate -s "$new" "$FILL" || return 1; fi
        sync -f "$FILL"; sleep 2
        awk -v f="$(pool_free)" 'BEGIN {exit !(f < 2)}' && { rm -f "$FILL"; say "fill_to: below 2 % free — the filler removed"; return 1; }
        awk -v f="$(pool_free)" -v w="$want" 'BEGIN {d = f - w; exit !(d < 0.1 && d > -0.1)}' && { say "fill_to: $(pool_free) % free (filler $new bytes)"; return 0; }
    done
    say "fill_to: $(pool_free) % free after six tries (wanted $want)"; return 1
}
theme_item() { jq -c --arg n "$1" '[.items // {} | to_entries[] | .value | select((.[1] // "" | tostring) | contains($n))][0]' "$D/mediacache/mediacache_themes.json" 2>/dev/null; }
if ((FLOOR)); then
    # her X off for this pass: at ~92 % used her X 80 would move the server's other «Cache: yes» shares and say «target missed»
    mv_x 0 || ok=0
    # appdata's ⟦Minimum free space⟧ (Unraid sets ~10 % of the pool when the share is made: 30 GB on test3) refuses every
    # new file through /mnt/user below it — the office's data folder lies there (the mailbox: «agent_away mailbox_write»,
    # his status and themes-floor.json): set to 0 for this pass by Unraid's own form, its cfg put back byte for byte after
    # (INV-UNRAID-SAME) — and by the undo, whatever happens
    AF0=$(_st_cfg_val "$ST_SHARES_CFG/appdata.cfg" shareFloor)
    cp -p "$ST_SHARES_CFG/appdata.cfg" "$KEEP/appdata.cfg.orig"
    jt_appdata_floor_back() {
        [[ -f $KEEP/appdata.cfg.orig ]] || return 0
        cmp -s "$KEEP/appdata.cfg.orig" "$ST_SHARES_CFG/appdata.cfg" && [[ $(_st_share_ini appdata floor) == "$AF0" ]] && return 0
        share_apply appdata "shareFloor=$AF0"
        cmp -s "$KEEP/appdata.cfg.orig" "$ST_SHARES_CFG/appdata.cfg" \
            || { cp "$KEEP/appdata.cfg.orig" "$ST_SHARES_CFG/appdata.cfg" && _st_emcmd 'cmdStatus=Apply' >/dev/null; }
        _st_until 10 _st_is "$AF0" _st_share_ini appdata floor || { say "appdata's minimum free space not back: $(_st_share_ini appdata floor), want $AF0"; return 1; }
        say "appdata's minimum free space back: $AF0 KB, its cfg as it was"
    }
    undo_push jt_appdata_floor_back
    h_info appdata-floor "appdata's ⟦Minimum free space⟧ was ${AF0:-none} KB ($(stat -f -c '%b %S' /mnt/cache | awk -v f="${AF0:-0}" '{printf "%.1f", f * 1024 * 100 / ($1 * $2)}') % of the pool) — below it the office can't write its data folder; 0 for the floor pass"
    share_apply appdata shareFloor=0 || { say "appdata's minimum free space not set to 0"; ok=0; }
    say_cmd df -B1 /mnt/cache
    undo_push rm -f "$FILL"                       # the filler goes first, whatever happens
    bt=/mnt/cache/$S/$FM/$FB/theme.mp3 ct=/mnt/cache/$S/$FM/$FC/theme.mp3
    # ---- F0: below the floor before any look, a new title the server names (a small theme on disk1)
    put disk1 "$FM/$FC/$FC.mkv" 256 && put disk1 "$FM/$FC/theme.mp3" 48 || ok=0
    THEMES+=("$FM/$FC/theme.mp3")
    lib_add m6 "$FC" && lib_named || ok=0
    if [[ $(_st_share_ini appdata floor) == 0 ]] && fill_to 8; then
        say_cmd df -B1 /mnt/cache
        frF0=$(pool_free)
        real_run F0
        sF0=$(jq -c '.themes // {}' "$st" 2>/dev/null)
        [[ -f $TF ]] && evidence "$TF" themes-floor-F0.json >/dev/null
        nl0=$(grep -E 'theme\.mp3: der Pool hat nur noch .* \(Notreserve 10 %\) – keine Disk angeschaut, 1 theme\.mp3 warten weiter' "$KEEP/log-F0.txt" | head -1)
        nF0="$(floor_new)/$(floor_told)"
        [[ -n $nl0 && ! -f $ct && -f /mnt/disk1/$S/$FM/$FC/theme.mp3 && $(jq -r '[.looked, .fetched, .floor, (.floor_percent == 10)] | @tsv' <<<"$sF0") == $'0\t0\t1\ttrue' \
           && -f $TF ]] && floor_told_ok 1 \
            && cell floor-new-title 1 "pool $frF0 % free: «${nl0:0:220}»; status $(jq -c '{to_look, looked, fetched, waiting, floor, floor_percent}' <<<"$sF0"); themes-floor.json $(cat "$TF"); told once — the centre: $(floor_events), Unraid: $(comm -13 "$KEEP/floor-notes-0.txt" <(floor_notes) | paste -sd' ')" \
            || cell floor-new-title 0 "pool $frF0 % free; log: ${nl0:-none}; theme on the pool: $([[ -f $ct ]] && echo yes || echo no); status $sF0; themes-floor.json: $([[ -f $TF ]] && cat "$TF" || echo no); floor notifications (Unraid/decided) $nF0; the centre: $(floor_events)"
    else
        cell floor-new-title 0 "the pool not brought to ~8 % free ($(pool_free) %), or appdata's minimum free space not 0 ($(_st_share_ini appdata floor))"
    fi
    # ---- F1: just above the floor, a new title whose theme.mp3 is 2 GiB (fallocate on disk2, nothing written): the per-file
    # floor hit for sure — fetched it would leave < 10 % free with ~10.3 % before (the window is 0.67 % of the 300 GB pool)
    put disk2 "$FM/$FB/$FB.mkv" 512 && fallocate -l 2G "/mnt/disk2/$S/$FM/$FB/theme.mp3" && chown nobody:users "/mnt/disk2/$S/$FM/$FB/theme.mp3" \
        && chmod 666 "/mnt/disk2/$S/$FM/$FB/theme.mp3" || ok=0
    THEMES+=("$FM/$FB/theme.mp3")
    lib_add m5 "$FB" && lib_named || ok=0
    if [[ -n ${sF0:-} ]] && fill_to 10.33 && awk -v f="$(pool_free)" 'BEGIN {exit !(f >= 10.1 && f <= 10.6)}'; then
        say_cmd df -B1 /mnt/cache
        frF1=$(pool_free)
        real_run F1
        sF1=$(jq -c '.themes // {}' "$st" 2>/dev/null)
        evidence "$D/mediacache/mediacache_themes.json" themes-state-F1.json >/dev/null
        itF1=$(theme_item "$FB")
        wl=$(grep -F '[theme.mp3 WARTET: Pool fast voll]' "$KEEP/log-F1.txt" | grep -F "$FB/theme.mp3" | grep -F 'Notreserve 10 %' | head -1)
        nF1="$(floor_new)/$(floor_told)"; floor_told_ok 1 && okF1=1 || okF1=0
        [[ ! -f $bt && -f /mnt/disk2/$S/$FM/$FB/theme.mp3 && -f $ct && -n $wl && $(jq -r '.[2]' <<<"$itF1") == wait \
           && $(jq -r '[.fetched, .floor] | @tsv' <<<"$sF1") == $'1\t1' && -f $TF ]] \
            && cell floor-waits 1 "pool $frF1 % free: «${wl:0:220}»; the named small one fetched now; status $(jq -c '{to_look, looked, fetched, waiting, floor, floor_percent}' <<<"$sF1")" \
            || cell floor-waits 0 "pool $frF1 % free; 2 GiB theme on the pool: $([[ -f $bt ]] && echo yes || echo no), small one: $([[ -f $ct ]] && echo yes || echo no); log: ${wl:-none}; state $itF1; status $sF1; themes-floor.json: $([[ -f $TF ]] && cat "$TF" || echo no)"
        # ---- F2: below the floor again: no look
        if fill_to 8; then
            say_cmd df -B1 /mnt/cache
            frF2=$(pool_free)
            real_run F2
            sF2=$(jq -c '.themes // {}' "$st" 2>/dev/null)
            evidence "$D/mediacache/mediacache_themes.json" themes-state-F2.json >/dev/null
            itF2=$(theme_item "$FB")
            nl=$(grep -E 'theme\.mp3: der Pool hat nur noch .* keine Disk angeschaut, 1 theme\.mp3 warten weiter' "$KEEP/log-F2.txt" | head -1)
            [[ -n $nl && -n $itF1 && $itF2 == "$itF1" && $(jq -r '[.looked, .fetched, .floor] | @tsv' <<<"$sF2") == $'0\t0\t1' \
               && ! -f $bt && -f /mnt/disk2/$S/$FM/$FB/theme.mp3 ]] \
                && cell floor-no-look 1 "pool $frF2 % free: «${nl:0:220}»; the waiting title's state untouched $itF2; status $(jq -c '{to_look, looked, fetched, waiting, floor}' <<<"$sF2")" \
                || cell floor-no-look 0 "pool $frF2 % free; log: ${nl:-none}; title's state before $itF1, after $itF2; status $sF2; theme on the pool: $([[ -f $bt ]] && echo yes || echo no)"
            nF2="$(floor_new)/$(floor_told)"
            ((okF1)) && floor_told_ok 1 && [[ -f $TF ]] && cell floor-told-once 1 "still told once after the two runs since (F1, F2): the centre $(floor_events); themes-floor.json kept $(cat "$TF")" \
                || cell floor-told-once 0 "floor notifications (Unraid/decided) after F1 $nF1, after F2 $nF2 (want one decided, Unraid's the sent ones); themes-floor.json: $([[ -f $TF ]] && cat "$TF" || echo no); the centre: $(floor_events)"
        else
            cell floor-no-look 0 "the pool not brought to ~8 % free ($(pool_free) %)"
        fi
    else
        cell floor-waits 0 "not run: F0 didn't run, or the pool not brought to ~10.3 % free ($(pool_free) %)"
    fi
    rm -f "$FILL"
    sync -f "/mnt/cache/$SF" 2>/dev/null; sleep 2
    say_cmd df -B1 /mnt/cache
    frF3=$(pool_free)
    if awk -v f="$frF3" 'BEGIN {exit !(f > 20)}' && [[ -n ${sF1:-} ]]; then
        real_run F3
        sF3=$(jq -c '.themes // {}' "$st" 2>/dev/null)
        evidence "$D/mediacache/mediacache_themes.json" themes-state-F3.json >/dev/null
        nF3="$(floor_new)/$(floor_told)"
        [[ -f $bt && -f $ct && $(onarray) == 0 && $(onpool) == ${#THEMES[@]} && ! -f $TF \
           && $(jq -r '[.fetched, .floor] | @tsv' <<<"$sF3") == $'1\t0' ]] && floor_told_ok 1 \
            && cell floor-cleared 1 "filler gone (pool $frF3 % free): the waiting 2 GiB theme.mp3 fetched; themes-floor.json gone; $(jq -c '{to_look, looked, fetched, fetched_bytes, waiting, floor}' <<<"$sF3"); still told once" \
            || cell floor-cleared 0 "pool $frF3 % free; on the pool $(onpool)/${#THEMES[@]}, on the array $(onarray); themes-floor.json: $([[ -f $TF ]] && cat "$TF" || echo no); status $sF3; floor notifications (Unraid/decided) $nF3"
    else
        cell floor-cleared 0 "not run: pool $frF3 % free after the filler went, or the floor runs didn't run"
    fi
    jt_appdata_floor_back || ok=0
    mv_x_back || ok=0
fi

# ------------------------------------------- his switch off, her field still naming theme.mp3: he gives them back as ever
themes_switch() { local r; r=$(_st_ask_secret jack.save <<<"$(jq -c --argjson t "$1" --argjson m "$mf0" '.settings.themes = $t | .settings.min_free_percent = $m' <<<"$set")") \
    || { say "themes_switch: his save was refused: $(jq -c '.error' <<<"$r")"; return 1; }; [[ $(jq -r '.themes' "$JS") == "$1" ]]; }
if mv_settings_save "$(jq -c '.global.keep_ext = ["mp3"] | .global.keep_names = ["theme.mp3"]' <<<"$mset")" && themes_switch false; then
    real_run OFF
    [[ $(onarray) == $((${#THEMES[@]} - 1)) && $(onpool) == 1 && -f /mnt/cache/$S/$FM/$F1/theme.mp3 && -z $(section) && -f /mnt/cache/$S/$C/ours.mp3 ]] \
        && films | grep -qxF "/mnt/cache/$S/$FM/$F1/theme.mp3" \
        && cell themes-off 1 "$(onarray) theme.mp3 back on the array, the section gone; the one of the film on deck stays with it, on his list; our own mp3 stays on the pool" \
        || cell themes-off 0 "themes on the array $(onarray)/${#THEMES[@]}, on the pool $(onpool); section $(section | grep -c .); our mp3 on the pool $([[ -f /mnt/cache/$S/$C/ours.mp3 ]] && echo yes || echo NO)"
else cell themes-off 0 "her field or his switch not saved"; fi
mv_x_back || ok=0

# ------------------------------------------------------------------- his let-go with «bring the films back»
sleep 3                       # (the run before ended this very second: its marker is not the release's)
t3=$(_sc_now)
ask jack.letgo_look '{}' >/dev/null
lk=$(ask_last '.pool')
ask jack.letgo '{"confirm":true,"release":true}' >/dev/null && expect_ok jack.letgo
rel=$(ask_last '.release')
wait_for 1800 "his release to end" _jack_done "$t3"
evidence "$st" status-release.json >/dev/null
sr=$(jq -c '{mode, result, cleanup, themes}' "$st" 2>/dev/null)
fa=$(ls /mnt/disk[0-9]*/"$S/$FM/$F1/$F1.mkv" 2>/dev/null | head -1)
nt=${#THEMES[@]}
[[ $(onarray) == "$nt" && $(onpool) == 0 && -n $fa && -z $(section) ]] \
    && cell letgo-back 1 "every theme ($nt) and the film back on the array, the section gone; look $lk; $sr" \
    || cell letgo-back 0 "themes on the array $(onarray)/$nt, on the pool $(onpool); film back: ${fa:-no}; section: $(section | grep -c .); look $lk; release $rel; $sr"
cp -p "$D/mediacache/logs/mediacache.log" "$KEEP/mediacache.log" 2>/dev/null && evidence "$KEEP/mediacache.log" >/dev/null
# nothing of the share ever on disk3/disk4 (its files are all back on the array now: where they lie is where they went)
d34=$(ls -d /mnt/disk3/"$S" /mnt/disk4/"$S" 2>/dev/null | paste -sd' ')
[[ -z $d34 ]] && cell not-disk34 1 "nothing of $S on disk3/disk4 (⟦Included disk(s)⟧ disk1,disk2)" || cell not-disk34 0 "$S on: $d34"
allow INV-COUNTS "the joint run's fetch and the let-go's release are Jack Streamer's, not hers (as M7)"
expect_changes "share|$S|*"
((FLOOR)) && expect_changes "share|$SF|*"        # the filler's share: the backup's plan sees a new share
check standard
scenario_end
