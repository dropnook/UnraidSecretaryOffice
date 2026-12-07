#!/bin/bash
# The «do» of the person in the held room (README.md, «A room for a person»; the sheet they get is dead-owner.txt). On the Mac:
#   dead-owner.sh <their folder> <file with the access data> "<host> <web port> <browser port> <until>" <command …>
# Every call and its answer is written down in log.txt of their folder.
set -u
here=$(cd "$(dirname "$0")" && pwd)
owner=$1 access=$2; read -r HOST WEB CDP UNTIL <<< "$3"; shift 3
cmd=${1:-}; (($#)) && shift
[[ -n $cmd ]] || { cat "$owner/SHEET.txt"; exit 2; }
if [[ $cmd == note ]]; then printf '%s %s\n' "$(date +%T)" "$*" >> "$owner/notes.txt"; echo noted; exit 0; fi
[[ ! -e $owner/closed && ! -e $owner/done ]] || { echo "The room is closed. Your notes still work: do note '<text>'"; exit 2; }
far() { local a q=''; for a in "$@"; do q="$q $(printf %q "$a")"; done; ssh -o BatchMode=yes -o ConnectTimeout=10 -o ServerAliveInterval=15 "$HOST" "bash /tmp/uso-dead-new/dead-hands.sh$q"; }
web() { node "$here/dead-browser.mjs" --port "$CDP" --pictures "$owner/pictures" "$@"; }
{
    printf '\n%s > do %s' "$(date +%T)" "$cmd"; (($#)) && printf ' «%s»' "$@"; echo
} >> "$owner/log.txt"
{
    case $cmd in
        time) echo "It is $(date +%H:%M). The room closes at $UNTIL, three minutes earlier for you." ;;
        done) : > "$owner/done"; echo "Thank you. The server is put back now. Your notes still work: do note '<text>'" ;;
        open-office) web open "http://127.0.0.1:$WEB/SecretaryOffice" ;;
        see|click|type|choose) web "$cmd" "$@" ;;
        shares|share-add|docker|apps|app-add|app-start|app-stop|app-log|templates|vms|install-kopia|kopia|install-office|terminal) far "$cmd" "$@" < /dev/null ;;
        kopia-connect) far kopia-connect "$@" < "$access" ;;
        *) echo "There is no «$cmd». The sheet: $owner/SHEET.txt"; false ;;
    esac
    rc=$?; ((rc == 0)) || echo "(it ended with $rc)"
    exit $rc
} 2>&1 | tee -a "$owner/log.txt"
exit "${PIPESTATUS[0]}"
