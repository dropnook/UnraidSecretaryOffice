#!/bin/bash
# GitHub #28 (2.0.3): the same device plays the same film twice, in between the file went back to the array — Jack Streamer's
# «live» fetches it both times. On Tower's real servers: Emby (its session number stays the same for every playback on a
# device), Plex direct and Plex converting (it names no file then, also when it only repacks: asked from the title). In the
# second converted playback the joint run (his and Ms. Moverelli's) comes by: the film stays on the pool while it plays (until 2.0.2 it went back).
# The players are the servers' own playback reports; his look is started by hand and the wait (a minute) shortened by
# setting the first sight back, so the whole takes under 3 minutes. The film lies on disk1 again at the end.
. "$(dirname "$0")/lib.sh"
scenario_begin jack-lv-play-twice-run
needs tower docker
REL='media/Familienfilme/Der erste Schultag (2017)/Der erste Schultag (2017).mkv'
DISK=/mnt/disk1 POOL=/mnt/cache
KEY=$(_st_env EMBY_API_KEY)
PLEX=http://127.0.0.1:32400 EMBY=http://127.0.0.1:8096
skip() { echo "$1" >"$KEEP/.skip"; scenario_end; }
[[ -f $DISK/$REL && ! -e $POOL/$REL ]] || skip "needs «${REL##*/}» on disk1 and not on the pool"
[[ -n $KEY ]] && _st_ct_up EmbyServer && _st_ct_up Plex || skip "needs Emby with its key in scenarios.env, and Plex"
RK=$(curl -s -m 10 -H Accept:application/json "$PLEX/library/sections/1/all" | jq -r --arg f "/$REL" '.MediaContainer.Metadata[]? | select(any(.Media[].Part[]; .file == $f)) | .ratingKey' | head -1)
em() { curl -s -m 10 -H "X-Emby-Token: $KEY" -H "X-Emby-Authorization: MediaBrowser UserId=\"$EU\", Client=\"USO Test\", Device=\"USO Test TV\", DeviceId=\"uso-play-twice\", Version=\"1.0\"" -H 'Content-Type: application/json' "$@"; }
# the person with nothing lined up: his real run then fetches little or nothing beside what this scenario is about
EU=''
for u in $(em "$EMBY/Users" | jq -r '.[].Id'); do
    n=$(( $(em "$EMBY/Users/$u/Items/Resume?Limit=9" | jq '.Items | length') + $(em "$EMBY/Shows/NextUp?UserId=$u&Limit=9" | jq '.Items | length') ))
    [[ -z $EU || $n -lt $least ]] && EU=$u least=$n
done
EI=$(em "$EMBY/Items?Recursive=true&IncludeItemTypes=Movie&Fields=Path" | jq -r --arg f "/mnt/$REL" '.Items[]? | select(.Path == $f) | .Id' | head -1)
[[ -n $RK && -n $EU && -n $EI ]] || skip "the film isn't in Plex's or Emby's library (Plex «$RK», Emby «$EI»)"
sum0=$(md5sum <"$DISK/$REL") st0=$(stat -c '%U:%G %a %Y' "$DISK/$REL") dir0=$(stat -c '%U:%G %a' "$(dirname "$DISK/$REL")")

# what his real run fetched beside it: back to the disk the inventory from before names
media_back() {
    local rel size mt _ base a b d made
    while IFS=$'\t' read -r rel size mt _ base; do
        a=$POOL/media/$rel b=/mnt/$base/media/$rel
        [[ $base == disk* && -f $a && ! -e $b && $(stat -c '%s %Y' "$a") == "$size $mt" ]] || continue
        d=$(dirname "$b") made=(); while [[ ! -d $d ]]; do made+=("$d"); d=$(dirname "$d"); done
        ((${#made[@]})) && mkdir -p "$(dirname "$b")" && chown nobody:users "${made[@]}" && chmod 777 "${made[@]}"
        mv -- "$a" "$b" || return 1
        d=$(dirname "$a"); while [[ $d == "$POOL"/media/* ]] && rmdir -- "$d" 2>/dev/null; do d=$(dirname "$d"); done
    done <"$1"
}
# the film back to where it lay, whatever happened (also between two playbacks)
film_back() {
    [[ -f $POOL/$REL && ! -e $DISK/$REL ]] || return 0
    local d; d=$(dirname "$DISK/$REL")
    [[ -d $d ]] || { mkdir -p "$d" && chown "${dir0% *}" "$d" && chmod "${dir0##* }" "$d"; }
    mv -- "$POOL/$REL" "$DISK/$REL" && rmdir -- "$(dirname "$POOL/$REL")" 2>/dev/null
    return 0
}
EPLAY=''
stop_all() {
    # with the ids of what plays: without them Emby answers 204 and leaves the title in the session
    [[ -n $EPLAY ]] && em -o /dev/null -X POST "$EMBY/Sessions/Playing/Stopped" -d "$EPLAY"
    local t; for t in usodirect usorepack; do
        curl -s -m 10 -o /dev/null "$PLEX/:/timeline?ratingKey=$RK&key=%2Flibrary%2Fmetadata%2F$RK&state=stopped&time=0&duration=25000&$(px_ids $t)"
        curl -s -m 10 -o /dev/null "$PLEX/video/:/transcode/universal/stop?session=$t"
    done
    return 0
}
px_ids() { echo "X-Plex-Client-Identifier=$1&X-Plex-Product=Plex%20Web&X-Plex-Platform=Chrome&X-Plex-Device-Name=USO%20Test&X-Plex-Session-Identifier=$1&session=$1"; }
play() { # emby | direct | repack
    local q v prof
    case $1 in
        emby)
            v=$(em "$EMBY/Items/$EI/PlaybackInfo?UserId=$EU" | jq -c --arg i "$EI" '{ItemId: $i, MediaSourceId: .MediaSources[0].Id, PlaySessionId, PlayMethod: "DirectStream", PositionTicks: 0, CanSeek: true}')
            EPLAY=$v
            em -o /dev/null -w "Emby: playing → %{http_code}\n" -X POST "$EMBY/Sessions/Playing" -d "$v"
            return ;;
        repack)
            prof=$(jq -rn '"add-transcode-target(type=videoProfile&context=streaming&protocol=hls&container=mpegts&videoCodec=h264&audioCodec=aac)"|@uri')
            q="$(px_ids usorepack)&path=%2Flibrary%2Fmetadata%2F$RK&protocol=hls&directPlay=0&directStream=1&directStreamAudio=1&hasMDE=1&mediaIndex=0&partIndex=0&fastSeek=1&copyts=1&X-Plex-Client-Profile-Extra=$prof"
            curl -s -m 20 -o /dev/null "$PLEX/video/:/transcode/universal/decision?$q"
            v=$(curl -s -m 20 "$PLEX/video/:/transcode/universal/start.m3u8?$q" | grep -v '^#' | head -1)
            curl -s -m 20 -o /dev/null "$PLEX/video/:/transcode/universal/$v" ;;
    esac
    curl -s -m 10 -o /dev/null "$PLEX/:/timeline?ratingKey=$RK&key=%2Flibrary%2Fmetadata%2F$RK&state=playing&time=500&duration=25000&$(px_ids "uso$1")"
}
look() { php "$P/agent/agent.php" job jack-playing >/dev/null 2>&1; }
live=$D/mediacache/live.json
fetched() { [[ -f $POOL/$REL && ! -e $DISK/$REL ]] && jq -e --argjson t "$1" '.entries[0] | .result == "fetched" and .time >= $t' "$live" >/dev/null 2>&1 && ! pgrep -f '[e]mbycache live' >/dev/null; }
playback() { # <kind> <1|2>: played past the wait; 0 when fetched
    local t0; t0=$(date +%s)
    play "$1"; sleep 1
    look
    jq 'map_values(.first -= 120)' "$RUN/jack-playing-seen.json" >"$KEEP/seen.json" && cat "$KEEP/seen.json" >"$RUN/jack-playing-seen.json"
    look
    if wait_for 40 "his fetch ($1, playback $2)" fetched "$t0"; then
        h_cell "$1-$2" 1 "playback $2 ($1): fetched from $(jq -r '.entries[0].disk' "$live"), «$(jq -r '.entries[0].method' "$live")» at $(jq -r '.entries[0].server' "$live")"
    else
        say "his looks saw: $(jq -c . "$RUN/jack-playing-seen.json" 2>/dev/null)"
        h_cell "$1-$2" 0 "playback $2 ($1): not fetched — his list says $(jq -c '.entries[0] // {} | {result, why, times}' "$live" 2>/dev/null)"
        return 1
    fi
}

undo_push jack_unhire LV
h_mv_set_up LV || _row state MV-SETUP red "her setup failed"
mv_settings_note LV
[[ -d $D/mediacache ]] || printf 'new\n' >"$(_st_dir LV)/mediacache.new"
printf 'hired\n' >"$(_st_dir LV)/jack.hired"
ask office.hire '{"desks":["jack"]}' >/dev/null
undo_push bash -c "$(declare -p REL DISK POOL dir0); $(declare -f film_back); film_back"
# his setup, for these people ([] = everyone)
his_setup() {
    local set; set=$(jq -nc --argjson v "$1" --arg k "$KEY" --arg e "$EMBY" --arg p "$PLEX" '{settings: {live: true, live_wait: 1, live_switch: false, run_sleep: false,
    instances: [{url: $e, api_key: $k, type: "emby", servername: "Emby", path_mappings: {"/mnt/media": "/mnt/user/media"}},
                {url: $p, api_key: "0000usowip0000standin0000key0000", type: "plex", servername: "Plex", path_mappings: {"/media": "/mnt/user/media"}}],
    libraries: ["Filme"], library_types: {"Filme": "movies"}, valid_users: $v, number_episodes: 1, user_budgets: {}, people: [], cache_path: "/mnt/cache", cache_budget: "50G"}}')
    _st_ask_secret jack.save <<<"$set" >"$KEEP/save.json" || { _row state JACK-SETUP red "his save refused: $(jq -c .error "$KEEP/save.json")"; return 1; }
    rm -f "$KEEP/save.json"
}
FEW=$(jq -nc --arg u "$EU" '[$u, "admin"]')
his_setup "$FEW" || scenario_end
# her ini names his list for the share he works in, as her setup page does while he is hired
her=$(jq -c --arg l "$(_st_jack_list_user)" '.shares.media = ((.shares.media // {skip: false, min_age: null, move_when_used_above: null, files: [], patterns: []})
    | .files = ((.files // []) + [$l] | unique))' "$(_st_dir LV)/moverelli.settings")
mv_settings_save "$her" || { _row state MV-LIST red "her save refused: $(ask_last '.error')"; scenario_end; }
track_share media
snap_before
undo_push bash -c "$(declare -p POOL); $(declare -f media_back); media_back \"\$1\"" _ "$KEEP/before/inventory/media.tsv"
st=$D/mediacache/status.json
real_run() { # his real run, to its end — with Ms. Moverelli there it is the joint run: hers after his
    local t0; t0=$(date +%s); sleep 1
    ask jack.start_run '{"mode":"run"}' >/dev/null || return 1
    expect_ok jack.start_run
    wait_for 90 "his real run" bash -c "[[ \$(stat -c %Y '$st' 2>/dev/null || echo 0) -gt $t0 && \$(jq -r '.result // empty' '$st') != '' ]] && ! pgrep -f '[j]ack-run[.]php' >/dev/null" && wait_night
}
real_run || { _row state JACK-RUN red "his first real run didn't go: $(ask_last '.error')"; scenario_end; }      # «live» wants the list it writes
for kind in emby direct repack; do
    # Emby names no person for a playback reported with an API key: everyone counts then (only for the look, no run goes)
    [[ $kind == emby ]] && his_setup '[]'
    playback "$kind" 1
    stop_all; sleep 1; look; look          # the playback is over: the title is gone from the session at two looks in a row
    film_back
    playback "$kind" 2 || { stop_all; film_back; [[ $kind == emby ]] && his_setup "$FEW"; continue; }
    if [[ $kind == repack ]]; then
        play repack                        # still on
        real_run
        [[ -f $POOL/$REL && ! -e $DISK/$REL ]] && grep -qxF "$POOL/$REL" "$(_st_jack_list)" \
            && h_cell run-keeps-converted 1 "the joint run while Plex converts it: the film stays on the pool and on his list" \
            || h_cell run-keeps-converted 0 "the joint run took the film back while Plex converts it (on the array: $([[ -e $DISK/$REL ]] && echo yes || echo no))"
    fi
    stop_all; sleep 1; look; look
    film_back
    [[ $kind == emby ]] && his_setup "$FEW"
done
cp -p "$live" "$KEEP/live.json" 2>/dev/null; evidence "$KEEP/live.json" >/dev/null
media_back "$KEEP/before/inventory/media.tsv" || _row state media_back red "what his real run fetched could not be put back"
[[ $(md5sum <"$DISK/$REL") == "$sum0" && $(stat -c '%U:%G %a %Y' "$DISK/$REL") == "$st0" ]] && h_cell film-back 1 "the film is on disk1 as before" || h_cell film-back 0 "the film isn't on disk1 as before"
check standard
scenario_end
