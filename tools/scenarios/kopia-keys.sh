#!/bin/bash
# Kopia's own keys on their way to a partner (agent/lib/kopiakeys.php, 2.1.2), played for real on one server: a share that goes to a partner
# holds the folder of the Kopia that backs up. They arrive there and the office says so; «Make it a dataset of its own…» (the button's own
# order, by atd) keeps them here; the next run is «ok» without them and says a second dataset once; «Make it a folder again…» and they
# travel again - and it is said again, whatever «I know, thanks» was clicked before.
# Runs on the test server as root, with the tree under test - never the installed office: a data folder, two shares, a Kopia container with
# a password made here (nobody sees it), and a partner of its own: the real partner door of the same tree, receiving into a small pool in RAM.
# ssh between the two is a stand-in that starts the door as sshd's forced command would (as in tools/lab/partner-snaps-lab.sh).
#
#   kopia-keys.sh check            may it start? reads only
#   kopia-keys.sh run <tree>       <tree> is a copy of the repository, in a folder that ends in uso-wip-keys-tree: it is moved and changed (two lines
#                                  that give every job of atd's this test's data folder - without them it would work on the server's own)
#   kopia-keys.sh undo             the server as before; after an abort too, again and again. `run` ends with it by itself
#
# Only the names of key files are looked at and printed, never what is in them.
# Exit: 0 green, 1 red, 2 refused (nothing changed), 3 undone, but not all is as before.
set -u
PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
readonly PL=unraid-secretary-office
readonly N=uso-wip-keys
readonly W=/tmp/$N                                      # RAM: gone with a reboot, and so is the pool in it
readonly JN=/boot/config/plugins/$N                     # the journal: a file a step, written before it
readonly POOL=cache
readonly APP=$N-appdata PLACE=$N-place                  # the two shares
readonly KOPIA=$N-kopia
readonly KIMG=ghcr.io/imagegenius/kopia:latest
readonly RP=usokeys                                     # the partner's pool: $W/$RP.img
readonly ROOT=/mnt/addons/$N
readonly STAGE=/run/$N-stage
readonly ID=5ab0c1de
readonly US=/boot/config/plugins/user.scripts/scripts/${PL}_backup     # an engine outside the plugin's folder leaves a User Script here
readonly COPY=$RP/UnraidSecretaryOffice-partners/$ID/share-$APP
readonly KEYNAMES='(^|/)(repository\.config|[^/]*\.kopia-password)$'
RED=0

say() { printf '%s %s\n' "$(date +%T)" "$*"; }
cell() {            # <what> <command…>: green when the command says yes
    local what=$1; shift
    if "$@"; then say "  green  $what"; else say "  RED    $what"; RED=$((RED + 1)); fi
}
note() { mkdir -p "$JN" && printf '%s\n' "${2:-}" > "$JN/$1" && sync -f "$JN"; }
noted() { [[ -f $JN/$1 ]]; }
until_ok() { local n=$1; shift; while ((n-- > 0)); do "$@" >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }
share_unraid() { ( SC_DIR=$HERE; KEEP=$W/keep; KEEP_STASH=$W/keep/stash; . "$HERE/states-common.sh"; . "$HERE/states-shares.sh"; "$@" ); }
my_pool() { [[ $(zpool list -H -o name "$RP" 2>/dev/null) == "$RP" ]] && zpool status -P "$RP" | grep -qF "$W/$RP.img"; }       # never another's of that name
my_snaps() { zfs list -H -t snapshot -o name -r "$POOL/$APP" "$POOL/$PLACE" 2>/dev/null; }

looks() {           # what must be the same afterwards
    docker ps -a --no-trunc --format '{{.Names}} {{.ID}} {{.State}}' | grep -v "^$N" | sort
    zpool list -H -o name | grep -vx "$RP"
    zfs list -H -o name,guid,mounted,mountpoint | grep -v "^$RP[/[:space:]]"
    zfs list -H -t snapshot -o name,guid | grep -v "^$RP[/@]"
    ls -A /boot/config/shares /boot/config/plugins/user.scripts/scripts /boot/config/plugins/dockerMan/templates-user /root/.ssh 2>/dev/null
    stat -Lc '%n %a %u:%g' /mnt/user/*/
    (cd /boot/config && find plugins/$PL shares docker.cfg -type f ! -name '*mirror*' -exec md5sum {} + 2>/dev/null | sort -k2 | md5sum)
}

guards() {
    local l no=0; bad() { say "NO: $*"; no=1; }
    [[ $(id -u) == 0 && $(hostname) == Tower ]] || { bad "root on Tower only"; return 1; }
    [[ -d $JN ]] && bad "a journal is open in $JN: undo first"
    grep -q '^fsState="Started"' /var/local/emhttp/var.ini || bad "the array is not started"
    grep -q '^shareMoverActive="no"' /var/local/emhttp/var.ini || bad "the mover runs"
    l=$(ps -eo pid=,args= | grep -E '[r]un-local\.sh|/backup/[b]ackup\.sh|/backup/[s]etup\.sh|[a]gent\.php job |[p]lugin (install|update|remove)' | head -3)
    [[ -n $l ]] && bad "busy: $l"
    [[ -n $(atq) ]] && bad "jobs wait in atd's queue"
    l=$(cat /boot/config/plugins/$PL/*.cron 2>/dev/null | awk -v now="$(date '+%H %M')" 'BEGIN { split(now, n, " ") } $1 ~ /^[0-9]+$/ && $2 ~ /^[0-9]+$/ { in_ = ($2 * 60 + $1 - n[1] * 60 - n[2] + 1440) % 1440; if (in_ <= 30) print }')
    [[ -n $l ]] && bad "due within 30 minutes: $l"
    timeout 20 docker image inspect "$KIMG" >/dev/null 2>&1 || bad "Docker does not answer, or the image $KIMG is not here"
    [[ -n $(docker ps -aq --filter "name=^$N") ]] && bad "a container of an earlier run is left"
    for l in "$W" "$ROOT" "$US" "/mnt/$RP" "/mnt/$POOL/$APP" "/mnt/$POOL/$PLACE" "/boot/config/shares/$APP.cfg" "/boot/config/shares/$PLACE.cfg"; do [[ -e $l ]] && bad "left over: $l"; done
    zpool list -H -o name | grep -qx "$RP" && bad "a pool $RP is here"
    l=$(awk '/^MemAvailable/ { print int($2 / 1024) }' /proc/meminfo); ((l >= 1000)) || bad "only $l MB of memory available"
    return "$no"
}

# ------------------------------------------------------------------------------------------------------ the two offices
office() {          # <s|p> <php>: a function of the agent's, as that office; its answer as JSON
    local e=(); mapfile -t e < "$W/$1/env"
    env -i HOME=/root "${e[@]}" php -d date.timezone="$(sed -n 's/^timeZone="\(.*\)"/\1/p' /var/local/emhttp/var.ini)" -d display_errors=stderr -r 'define("AGENT_LIBRARY_ONLY", 1); define("OFFICE_WEB", "'"$W"'/s/tree/public"); require "'"$W"'/s/tree/agent/agent.php";
        try { $r = (function () { '"$2"' })(); } catch (Problem $e) { $r = ["problem" => $e->key, "params" => $e->params]; }
        echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";' 7>&- 8>&-
}
ask() { office s 'return handle('"'$1'"');'; }          # what a page sends to the agent
engine() { env -u XDG_RUNTIME_DIR bash "$W/s/tree/backup/$1" "${@:2}" </dev/null 7>&- 8>&-; }
# the page's state of Kopia's keys, after a look by the job (by atd): what the overview and the warning go by
keys() { office s '$s = backupReadSettings(BACKUP_DATA_DIR . "/settings.ini"); return backupKopiaKeys($s);'; }
keys_look() {       # the job as the agent asks for it, and its end
    local was; was=$(jq -r '.time // 0' "$W/s/data/backup/kopia-keys.json" 2>/dev/null || echo 0)
    sleep 1; office s 'kopiaKeysAsk("scenario", "open"); return true;' >/dev/null
    until_ok 60 looked_since "${was:-0}" || { say "the look at Kopia's keys did not end"; return 1; }
}
looked_since() { [[ $(jq -r '.time // 0' "$W/s/data/backup/kopia-keys.json" 2>/dev/null) -gt $1 ]]; }
# goes_to  -> the folders whose keys the office says go to the partner, one a line
goes() { keys | jq -r --arg id "$ID" '.partners[]? | select(.id == $id) | .ways[]? | .path // "env"'; }
known() { keys | jq -r '.known[]?'; }

offices() {         # <tree>
    local o env
    mkdir -m 700 -p "$W"/{bin,s/{data/{unraid-backup,partner,office},run,flash},p/{data/{partner,office},run,flash}} "$W/plain" || return 1
    mv "$1" "$W/s/tree" || return 1
    ssh-keygen -q -t ed25519 -N '' -f "$W/hostkey" || return 1
    cp /var/local/emhttp/disks.ini "$W/p/disks.ini" && printf '["%s"]\nname="%s"\nrotational="0"\nspundown="0"\nfsType="zfs"\n' "$RP" "$RP" >> "$W/p/disks.ini" || return 1
    for o in s p; do
        env=$(printf '%s\n' "PATH=$W/bin:$PATH" "OFFICE_DATA_DIR=$W/$o/data" "OFFICE_RUN_DIR=$W/$o/run" "OFFICE_TMP_DIR=$W/$o/run/tmp" "OFFICE_INBOX_DIR=$W/$o/run/inbox" \
            "OFFICE_PARTNER_FLASH=$W/$o/flash" "OFFICE_PARTNER_AUTH_KEYS=$W/$o/flash/authorized_keys" "OFFICE_PARTNER_HOST_KEY=$W/hostkey.pub" "OFFICE_PARTNER_BIN=$W/bin" \
            "OFFICE_NOTIFY_BIN=$W/bin/notify" "OFFICE_NOTIFY_HOME=$W/$o/run" "OFFICE_METRICS_DIR=$W/$o/run/metrics" "USONET_FLASH=$W/$o/flash/net" "USONET_RUN=$W/$o/run/net" \
            "UB_DATA=$W/$o/data/unraid-backup" "UB_STAGE=$STAGE" "UB_NO_NOTIFY=1" "UB_NOTIFY_BIN=$W/bin/notify" "UB_PARTNER_DIR=$W/$o/flash" \
            "UB_PARTNER_PAIRS=$W/$o/data/partner/pairs.json" "UB_TGT_ROOT=$ROOT/targets")
        [[ $o == p ]] && env+=$'\n'"OFFICE_DISKS_INI=$W/p/disks.ini"
        printf '%s\n' "$env" > "$W/$o/env"
        printf '{"hired":{"backup":1,"restore":1,"snapshot":1,"cleanup":1}}\n' > "$W/$o/data/office/staff.json"
    done
    # the jobs of atd's know nothing of this test but the tree they are started from: the tree tells them
    sed -i '0,/^declare(strict_types=1);$/s||&\nforeach (file("'"$W"'/s/env", FILE_IGNORE_NEW_LINES) ?: exit(9) as $l) { getenv(explode("=", $l, 2)[0]) === false \&\& putenv($l); } putenv("PATH='"$W/bin:$PATH"'");|' "$W/s/tree/agent/agent.php"
    sed -i "s|'/mnt/addons/UnraidSecretaryOffice/restored'|'$ROOT/restored'|" "$W/s/tree/agent/desks/restore-partner.php"
    for o in backup setup; do sed -i "1a set -a; . $W/s/env || exit 9; set +a" "$W/s/tree/backup/$o.sh"; done
    grep -q "$W/s/env" "$W/s/tree/agent/agent.php" && grep -q "$W/s/env" "$W/s/tree/backup/backup.sh" && grep -q "$W/s/env" "$W/s/tree/backup/setup.sh" && grep -q "'$ROOT/restored'" "$W/s/tree/agent/desks/restore-partner.php" || { say "the tree was not told where it works"; return 1; }
    php -l "$W/s/tree/agent/agent.php" >/dev/null && bash -n "$W/s/tree/backup/backup.sh" || { say "the tree cannot be run as it was told"; return 1; }

    for o in zfs zpool mbuffer pv mount umount virsh ssh-keygen; do ln -s "$(command -v "$o")" "$W/bin/$o" || return 1; done
    printf '#!/bin/bash\na="$*"; printf "%%s\\n" "${a//$'"'"'\\n'"'"'/ | }" >> %s/notify.log\n' "$W" > "$W/bin/notify"
    cat > "$W/bin/ssh" << SH
#!/bin/bash
# the partner's door, as its sshd would start it: by the key it comes with, in an empty environment
[[ "\$*" =~ /([0-9a-f]{8})\\.key ]] || { echo "Permission denied (publickey)." >&2; exit 255; }
who=\${BASH_REMATCH[1]}
grep -qs "uso-ticket:\$who\\$" $W/p/flash/authorized_keys && who=ticket-\$who
mapfile -t e < $W/p/env
printf '%s %s %s\n' "\$(date +%T)" "\$who" "\${@: -1}" >> $W/ssh.log
exec env -i HOME=/root LC_ALL=C "\${e[@]}" SSH_ORIGINAL_COMMAND="\${@: -1}" SSH_CONNECTION="127.0.0.1 50000 127.0.0.1 22" php $W/s/tree/agent/partner-door.php "\$who"
SH
    chmod 755 "$W/bin/notify" "$W/bin/ssh"
    touch "$W/s/flash/$ID.key" "$W/s/flash/$ID.known"                  # the stand-in looks at the name only
    chmod 600 "$W/s/flash/$ID."*
    o='$p = fn ($s, $r) => ["id" => "'$ID'", "name" => "keysvault", "address" => "127.0.0.1", "port" => 22, "host_keys" => ["SHA256:" . str_repeat("A", 43)],
        "my_key" => $s ? "SHA256:" . str_repeat("B", 43) : null, "their_key" => $r ? "SHA256:" . str_repeat("b", 43) : null, "send" => ["rate_mbit" => 0], "receive" => $r,
        "trust" => "mine", "paired" => time() - 60, "last_heard" => null, "last_answer" => null]; '
    [[ $(office s "$o"'partnerPairsWrite([$p(true, null)]); return count(partnerPairs());') == 1 ]] &&
        [[ $(office p "$o"'partnerPairsWrite([$p(false, ["pool" => "'$RP'", "quota_gb" => 1, "retention" => "7 4 6", "wake" => true])]); return count(partnerPairs());') == 1 ]] || { say "the pair was not written"; return 1; }
}

things() {          # the two shares, the partner's pool, Kopia with its keys in the share that goes
    local pw
    note shares "$APP $PLACE" && share_unraid share_make "$APP" only "$POOL" && share_unraid share_make "$PLACE" only "$POOL" || return 1
    [[ $(zfs get -H -o value mounted "$POOL/$APP") == yes ]] || { say "$APP is no dataset"; return 1; }
    mkdir -p "/mnt/$POOL/$APP"/{web/Bilder\ für\ Oma,second,leer} && head -c 3000000 /dev/urandom > "/mnt/$POOL/$APP/web/big.bin" \
        && head -c 300000 /dev/urandom > "/mnt/$POOL/$APP/web/Bilder für Oma/Ärger & Co (1).jpg" && echo second > "/mnt/$POOL/$APP/second/note.txt" \
        && chmod 640 "/mnt/$POOL/$APP/web/big.bin" && chown -R 99:100 "/mnt/$POOL/$APP/web" || return 1
    note pool "$RP" && truncate -s 1G "$W/$RP.img" && zpool create -f -o ashift=12 -o cachefile=none -m "/mnt/$RP" "$RP" "$W/$RP.img" || return 1

    mkdir -p "$ROOT"/{snapshots,btrfs-snap,targets} "/mnt/$POOL/$APP/kopia/cache" || return 1
    pw=$(openssl rand -hex 24)
    docker run -d --name "$KOPIA" --hostname kopia --network bridge -e PUID=0 -e PGID=0 -e UMASK=022 -e KOPIA_PERSIST_CREDENTIALS_ON_CONNECT=true \
        --env-file <(printf 'USERNAME=%s\nPASSWORD=%s\n' "$N" "$(openssl rand -hex 24)") -v "/mnt/user/$APP/kopia:/config" -v "/mnt/user/$APP/kopia/cache:/cache" \
        -v "$ROOT/snapshots:/uso:ro,slave" -v "$W/plain:/repo" "$KIMG" >/dev/null || return 1
    until_ok 60 docker exec "$KOPIA" kopia --version || return 1
    printf '%s\n' "$pw" | timeout 120 docker exec -i "$KOPIA" sh -c 'IFS= read -r KOPIA_PASSWORD; export KOPIA_PASSWORD; exec kopia --no-progress repository create filesystem --path=/repo --override-username=root --override-hostname=kopia' > "$W/repo.out" 2>&1 \
        || { say "no repository made"; return 1; }
    docker restart -t 10 "$KOPIA" >/dev/null
    until_ok 90 connected || { say "Kopia is not connected after its restart"; return 1; }
    [[ $(key_names "/mnt/$POOL/$APP/kopia" | wc -l) -ge 2 ]] || { say "Kopia keeps no keys in its folder: nothing to look for"; return 1; }
}
connected() { [[ $(docker inspect -f '{{.State.Running}}' "$KOPIA" 2>/dev/null) == true ]] && timeout 30 docker exec "$KOPIA" kopia repository status --json >/dev/null 2>&1; }
key_names() { find "$1" -type f -printf '%P\n' | grep -E "$KEYNAMES" | sort; }

setup() {
    local ub=$W/s/data/unraid-backup rc
    engine setup.sh --plan > "$W/plan.out" 2>&1 || { say "the plan failed: $(tail -3 "$W/plan.out" | tr '\n' ' ')"; return 1; }
    jq --arg app "$APP" --arg place "$PLACE" --arg k "$KOPIA" --arg root "$ROOT" --arg id "$ID" '
        ([.containers[].name] - [$k]) as $skip | [.vms[].name] as $vms | .P | with_entries(select(.key | test("^(dump|nextcloud|app)\\||\\|(partner|partner_place)$") | not))
        | with_entries(if (.key | test("^share\\|.*\\|mode$")) then .value = "off" else . end)
        | reduce $vms[] as $v (.; .["vm|\($v)|mode"] = "off" | .["vm|\($v)|prepare"] = "none")
        | . + {"share|\($app)|mode": "snapshot", "share|\($app)|partner": [$id], "share|\($place)|mode": "kopia", "general|partner_place": [$id], "general|dumps_share": $place,
               "general|mount_root": "\($root)/snapshots", "general|view_root": "\($root)/btrfs-snap", "general|keep_mounts": "no", "general|min_free_gb": "1",
               "docker|stop": "none", "docker|skip": $skip, "docker|no_stop": [], "docker|known": ($skip + [$k] | unique), "flash|mode": "off", "libvirt|mode": "off",
               "kopia|enabled": "yes", "kopia|container": $k, "kopia|identity": "root@kopia"}' "$ub/state/setup-plan.json" > "$W/decisions.json" || return 1
    engine setup.sh --apply="$W/decisions.json" > "$W/apply.out" 2>&1; rc=$?
    [[ $rc == 0 && $(jq -r .result "$ub/state/setup-status.json") == ok ]] && grep -q "^partner = $ID" "$ub/settings.ini" \
        || { say "the setup failed ($rc): $(jq -r '[.messages[] | select(.level != "ok" and .level != "hint") | .text] | join("; ")' "$ub/state/setup-status.json" 2>/dev/null | cut -c1-600)"; return 1; }
    # nothing of this server's own is in it
    [[ $(grep -c '^mode = \(snapshot\|kopia\)' "$ub/settings.ini") == 2 ]] || { say "settings.ini would back up more than the two shares"; return 1; }
}

# ------------------------------------------------------------------------------------------------------------- the steps
backup() {          # one run in a minute of its own; what it says of itself
    local ub=$W/s/data/unraid-backup
    while [[ $(date +%Y%m%d-%H%M) == "$(cat "$W/last-minute" 2>/dev/null)" ]]; do sleep 2; done
    date +%Y%m%d-%H%M > "$W/last-minute"
    head -c 200000 /dev/urandom > "/mnt/$POOL/$APP/web/new-$(date +%s).bin"
    engine backup.sh > "$W/run.out" 2>&1
    say "the backup: exit $?, $(jq -r '"\(.result) - " + ([.partner.done[]? | "\(.unit) \(if .from == null then "whole" else "from \(.from)" end) \(.bytes) B"] | join(", "))' "$ub/state/status.json")"
    grep -E 'WARNING' "$ub/logs/latest.log" | cut -c1-260 | sed 's/^/         /'
    SNAP=$(jq -r .snapshot "$ub/state/status.json")
}
result() { [[ $(jq -r .result "$W/s/data/unraid-backup/state/status.json") == "$1" ]]; }
part() {            # did that share's part go up from <snapshot>, as a part only?
    jq -e --arg u "share:$APP" --arg from "$1" '[.partner.done[] | select(.unit == $u)] | length == 1 and .[0].from == $from' "$W/s/data/unraid-backup/state/status.json" >/dev/null
}
said() { grep -E 'WARNING' "$W/s/data/unraid-backup/logs/latest.log" | grep -qF "$1"; }
with_snap() {       # <dataset@snapshot> <command…>: the command in a folder with that state, read-only
    local rc; mkdir -p "$W/look"; mount -t zfs -o ro "$1" "$W/look" || return 1
    "${@:2}" "$W/look"; rc=$?; umount "$W/look"; return $rc
}
sums() { (cd "$1" && find . -mindepth 1 \( -path ./kopia -o -path ./second \) -prune -o -mindepth 1 -printf '%P\t%y\t%s\t%m\t%U:%G\t%T@\n' | sort; find . \( -path ./kopia -o -path ./second \) -prune -o -type f -print0 | sort -z | xargs -0 sha256sum); }
there() { with_snap "$COPY@$SNAP" key_names; }
same() { with_snap "$POOL/$APP@$SNAP" sums > "$W/here.sums" && with_snap "$COPY@$SNAP" sums > "$W/there.sums" && [[ $(wc -l < "$W/here.sums") -gt 5 ]] && diff "$W/here.sums" "$W/there.sums"; }      # one after the other: both look in the same place
no_keys_there() { local n; n=$(there); [[ -z $n ]] || { say "         at the partner: $(paste -sd' ' <<< "$n")"; return 1; }; }
no_folder_there() { with_snap "$COPY@$SNAP" no_kopia_in; }
no_kopia_in() { [[ -d $1/web ]] && [[ -z $(ls -A "$1/kopia" 2>/dev/null) ]]; }
keys_there() { local n; n=$(there); [[ $(wc -l <<< "$n") -ge 2 ]] && say "         at the partner: $(paste -sd' ' <<< "$n")"; }
job_ended() { [[ $(jq -r '.result // "queued"' "$W/s/data/restore/$1/journal.json" 2>/dev/null) =~ ^(ok|failed|refused|warnings|stopped)$ ]]; }
order() {           # <dataset|folder> <folder in the share> <whose>: the button's look and order, and its job to the end
    local r id
    r=$(ask '{"action":"backup.'"$1"'_look","kind":"app","name":"'"$3"'","share":"'"$APP"'","dir":"'"$2"'"}')
    [[ $(jq -c .blockers <<< "$r") == "[]" ]] || { say "«$1» refused: $(jq -c '.blockers // .error' <<< "$r")"; return 1; }
    r=$(ask '{"action":"backup.'"$1"'_make","kind":"app","name":"'"$3"'","share":"'"$APP"'","dir":"'"$2"'","no_fresh_ok":true}')
    id=$(jq -r '.id // empty' <<< "$r"); [[ -n $id ]] || { say "«$1» not started: $(jq -c .error <<< "$r")"; return 1; }
    until_ok 240 job_ended "$id" || { say "the job $id did not end"; return 1; }
    say "         $(jq -r '"job \(.id): \(.result)\(if .reason then " " + .reason else "" end), " + ([.steps[] | "\(.do) \(.state)"] | join(", "))' "$W/s/data/restore/$id/journal.json")"
    [[ $(jq -r .result "$W/s/data/restore/$id/journal.json") == ok ]]
}
is_dataset() { [[ $(zfs get -H -o value mounted "$POOL/$APP/$1" 2>/dev/null) == yes ]]; }
warned() { goes | grep -qxF "$APP/kopia"; }
only_stored() { local g; g=$(goes); [[ $(wc -l <<< "$g") == 1 && $g == "$APP/.UnraidSecretaryOffice-trash/"*"/kopia.before-dataset-"* ]]; }
over() { keys | jq -e --arg id "$ID" '([.partners[]?.ways[]?] == []) and ([.past[]? | select(.ids == [$id] and .ready)] | length == 1)' >/dev/null; }
empty_storeroom() {     # her own order for exactly this test's entries, and her job for it to its end
    office s '$ids = []; foreach (clScan(false, false)["trash"]["runs"] as $r) { if (str_starts_with((string) $r["path"], "/mnt/'"$POOL/$APP"'/")) { $ids[] = $r["id"]; } }
        $r = $ids ? clPurge($ids, false, false) : []; for ($i = 0; $i < 600 && ($GLOBALS["clJobs"]["running"] || $GLOBALS["clJobs"]["queue"]); $i++) { clJobsTick(); usleep(100000); } return count($ids);' | grep -qx '[1-9][0-9]*' \
        && ! find "/mnt/$POOL/$APP/.UnraidSecretaryOffice-trash" -name 'kopia.before-dataset-*' 2>/dev/null | grep -q .
}
unknown() { [[ -z $(known) ]]; }
know_it() { ask '{"action":"backup.setup_decline","key":"notice|kopia_keys_known","value":["'"$ID|goes|$APP/kopia"'"]}' | jq -e .ok >/dev/null && known | grep -qxF "$ID|goes|$APP/kopia"; }

play() { travels && own_dataset && stays && travels_again; }
travels() {
    say "1 Kopia's folder goes along with its share"
    backup || return 1
    cell "the run ends well" result ok
    cell "the key files are at the partner" keys_there
    keys_look || return 1
    cell "the office says so" warned
    cell "«I know, thanks» is kept" know_it
}
own_dataset() {
    say "2 a dataset of its own, by the button's order"
    cell "the order, by atd" order dataset kopia "$KOPIA"
    cell "it is one" is_dataset kopia
    cell "Kopia runs on and is connected" until_ok 60 connected
    keys_look                                           # as the open page does after it: only this look tells the engine that it stays here on purpose
}
stays() {
    local was=$SNAP
    say "3 the next run"
    backup || return 1
    cell "it ends «ok»: that this stays here is no warning" result ok
    cell "only what changed travels" part "$was"
    cell "Kopia's folder is not in the partner's copy" no_folder_there
    cell "all the rest is the same there" same
    keys_look || return 1
    cell "the office says what still goes: the old copy in the storeroom, nothing else" only_stored
    cell "«I know, thanks» is forgotten with the folder" unknown
    say "  the storeroom emptied, as Ms. Dustdevil does it"
    cell "the old copy is gone" empty_storeroom
    keys_look || return 1                               # the agent asks for it by itself then
    backup || return 1
    cell "no key file at the partner" no_keys_there
    cell "all the rest is the same there" same
    keys_look || return 1
    cell "the office says: nothing goes any more, older copies there still hold them" over
    say "  a second dataset in the share"
    { rm -rf "/mnt/$POOL/$APP/second" && zfs create "$POOL/$APP/second" && echo second > "/mnt/$POOL/$APP/second/note.txt"; } || return 1
    backup; cell "the run says that one" said "$APP/second"
    backup; cell "… once" result ok
}
travels_again() {
    say "4 a folder again"
    cell "the order, by atd" order folder kopia "$KOPIA"
    cell "Kopia runs on and is connected" until_ok 60 connected
    backup || return 1
    cell "the key files are at the partner again" keys_there
    keys_look || return 1
    cell "the office says it again" warned
    cell "… though «I know, thanks» was clicked before" unknown
}

# -------------------------------------------------------------------------------------------------------------- the way back
undo() {
    local rc=0 p s
    [[ -d $JN ]] || { say "no journal: nothing to undo here"; return 0; }
    for s in $(atq | awk '{ print $1 }'); do at -c "$s" 2>/dev/null | grep -qF "$W/s/tree/" && atrm "$s"; done
    p=$(ps -eo pid=,args= | awk -v w="$W/s/tree/" 'index($0, w) && !/awk/ { print $1 }')
    if [[ -n $p ]]; then kill -TERM $p 2>/dev/null; for ((s = 0; s < 90; s++)); do kill -0 $p 2>/dev/null || break; sleep 1; done; fi
    docker rm -f "$KOPIA" >/dev/null 2>&1
    while read -r s; do umount "$s" 2>/dev/null || { sleep 2; umount "$s" || rc=1; }; done < <(awk -v a="$ROOT/" -v b="$STAGE" -v c="$W/" 'index($2, a) == 1 || $2 == b || index($2, c) == 1 { print $2 }' /proc/mounts | sort -r)
    [[ ! -d $STAGE ]] || rmdir "$STAGE" || rc=1
    if zpool list -H -o name | grep -qx "$RP"; then my_pool && zpool destroy -f "$RP" || { say "the pool $RP stays"; rc=1; }; fi
    [[ ! -d /mnt/$RP ]] || rmdir "/mnt/$RP" || rc=1
    if noted shares; then
        while read -r s; do zfs destroy -r "$s" || { sleep 3; zfs destroy -r "$s" || rc=1; }; done < <(zfs list -H -o name -r -d 1 "$POOL/$APP" "$POOL/$PLACE" 2>/dev/null | grep "^$POOL/$N-[a-z]*/")
        while read -r s; do zfs destroy "$s" || rc=1; done < <(my_snaps)
        for s in "$APP" "$PLACE"; do
            [[ -e /mnt/$POOL/$s || -e /boot/config/shares/$s.cfg ]] || continue
            [[ ! -d /mnt/$POOL/$s ]] || find "/mnt/$POOL/${s:?}" -xdev -mindepth 1 -delete || rc=1
            share_unraid share_remove "$s" && [[ ! -e /mnt/$POOL/$s && ! -e /boot/config/shares/$s.cfg ]] || { say "the share $s was not removed"; rc=1; }
        done
        # any dataset Mr. Restori put beside the share
        while read -r s; do zfs destroy -r "$s" || rc=1; done < <(zfs list -H -o name -d 1 "$POOL" | grep "^$POOL/$N-[a-z]*\.restored-")
    fi
    if [[ -e $US ]]; then
        if grep -qF "$W/s/tree/backup/backup.sh" "$US/script" 2>/dev/null; then rm -f "$US/script" "$US/name" && rmdir "$US" || rc=1; else say "$US is not this test's: it stays"; rc=1; fi
    fi
    for p in "$ROOT" "$W"; do
        [[ -e $p ]] || continue
        if grep -qF " $p/" /proc/mounts; then say "something is still mounted below $p"; rc=1; else rm -rf --one-file-system -- "${p:?}"; fi
    done
    [[ -c /dev/null ]] || { say "/dev/null is no device any more"; rc=1; }
    ((rc == 0)) || { say "not all undone: the journal stays, call undo again"; return 3; }
    if ! diff "$JN/looks.before" <(looks) > "$JN/looks.diff"; then say "NOT AS BEFORE:"; head -20 "$JN/looks.diff"; return 3; fi
    rm -f "${JN:?}"/{shares,pool,open,looks.before,looks.diff} && rmdir "$JN" || return 3
    say "the server is as before"
}

build() {           # <tree>
    [[ $1 == */$N-tree && -f $1/agent/agent.php && ! -e $1/.git ]] || { say "no copy of the repository in a folder $N-tree"; return 2; }
    guards || return 2
    mkdir -p "$JN" && looks > "$JN/looks.before" && note open "$(date '+%F %T')" || return 1
    mkdir -m 700 "$W" && offices "$1" && things && setup
}
run() {
    local rc
    build "$1"; rc=$?
    ((rc == 2)) && return 2
    trap 'trap - INT TERM HUP; say "ended from outside"; undo; exit 1' INT TERM HUP
    if ((rc == 0)); then play || { say "broken off"; RED=$((RED + 1)); }; else RED=1; fi
    trap - INT TERM HUP
    undo; rc=$?
    ((RED)) && { say "RED: $RED"; return 1; }
    ((rc)) && return "$rc"
    say "green"
}

[[ ${BASH_SOURCE[0]} == "$0" ]] || return 0             # sourced: only the functions
case ${1:-} in
    check) guards && say "free to start" || exit 2 ;;
    run) run "${2:?the copy of the repository}" ;;
    undo) undo ;;
    *) echo "kopia-keys.sh check | run <tree> | undo" >&2; exit 2 ;;
esac
