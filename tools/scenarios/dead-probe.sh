# The looks at the apps of the release test «server dead» (README.md, «Server dead»), sourced by dead-old.sh and dead-new.sh:
# the same question is asked on both servers, and the answers are compared on the Mac (dead-compare.mjs). Nothing here judges.

readonly WEB=uso-dead-web DB=uso-dead-db PG=uso-dead-pg NODUMP=uso-dead-nodump OFF=uso-dead-off
readonly STACK=uso-dead-stack FRONT=uso-dead-front BACK=uso-dead-back LAN=uso-dead-lan      # a compose project, its two services, its network
readonly AIMG=alpine:latest DIMG=mariadb:11
readonly PSRC=ghcr.io/immich-app/postgres:14-vectorchord0.3.0-pgvectors0.2.0    # the Postgres both servers have …
readonly PIMG=uso-dead-postgres:14                                              # … under a name that isn't Immich's: the office has a way of its own for that
readonly VMX=uso-dead-vm                               # the VM that boots (dead-vm.sh); part of a run when its disk was built
readonly WEBPORT=18089 STACKPORT=18090
readonly XSHARE=uso-dead-share                         # a share of the test's own, only in the leg with plain files: it comes back whole, into an empty one

# probe_kind <app>  -> what it is: web | stack | mariadb | postgres
probe_kind() { case $1 in "$WEB") echo web ;; "$STACK") echo stack ;; "$DB") echo mariadb ;; "$PG"|"$NODUMP") echo postgres ;; esac; }
# probe_bases <app>  -> its databases. «more» is made by hand beside the one the template names, as on a server several apps share
probe_bases() { case $1 in "$DB") echo dead more ;; "$PG"|"$NODUMP") echo dead ;; esac; }
# probe_files_of <app>  -> its folder whose files no program changes: compared file by file
probe_files_of() { case $1 in "$WEB") echo www ;; "$STACK") echo data ;; "$DB"|"$PG") echo notes ;; esac; }
# probe_secret <words>  -> the words, and what Kopia makes of a password it keeps in a file (base64, without its end: that depends on what follows)
probe_secret() { printf '%s\n' "$1"; printf '%s' "$1" | base64 | tr -d '\n=' ; echo; }

# probe_config <app>  -> the files that make it an app again (template, or compose file and .env): path, md5, by a tab
readonly TPL=/boot/config/plugins/dockerMan/templates-user
probe_config() {
    local f; local -a l=("$TPL/my-$1.xml"); [[ $1 == "$STACK" ]] && l=("/mnt/user/appdata/$STACK/compose.yaml" "/mnt/user/appdata/$STACK/.env")
    for f in "${l[@]}"; do [[ -f $f ]] && printf '%s\t%s\n' "$f" "$(md5sum < "$f" | cut -d' ' -f1)"; done
    return 0
}

# probe_sql <container> <mariadb|postgres> <database> <sql>  -> the answer, one line, fields by a space. Over TCP: while an image sets
# a new database up, its server listens on the socket only. No password is ever an argument
probe_sql() {
    case $2 in
        mariadb) timeout 60 docker exec "$1" sh -c 'MYSQL_PWD=$MARIADB_ROOT_PASSWORD exec mariadb -h127.0.0.1 -uroot -N -B -e "$2" "$1"' sh "$3" "$4" < /dev/null 2>/dev/null ;;
        postgres) timeout 60 docker exec "$1" sh -c 'PGPASSWORD=$POSTGRES_PASSWORD exec psql -X -q -tA -F " " -h 127.0.0.1 -U postgres -d "$1" -c "$2"' sh "$3" "$4" < /dev/null 2>/dev/null ;;
    esac | tr '\t' ' ' | tail -1
}
# probe_ready <container> <mariadb|postgres>
probe_ready() { [[ $(probe_sql "$1" "$2" "$([[ $2 == postgres ]] && echo postgres || echo mysql)" 'select 1') == 1 ]]; }
# probe_rows <container> <mariadb|postgres> <database>  -> «<rows> <md5 over all values in their order>»; empty: no such database or table
probe_rows() {
    case $2 in
        mariadb) probe_sql "$1" "$2" "$3" "set session group_concat_max_len = 10000000; select count(*), md5(group_concat(v order by id separator '')) from t" ;;
        postgres) probe_sql "$1" "$2" "$3" "select count(*), md5(string_agg(v, '' order by id)) from t" ;;
    esac
}
# probe_page <port>  -> the page's first line
probe_page() { curl -fsS -m 10 "http://127.0.0.1:$1/" 2>/dev/null | head -1 | cut -c1-200; }
# probe_files <folder>  -> path, kind, mode, owner, md5 of everything in it, by a tab
probe_files() {
    [[ -d $1 ]] || return 0
    (cd "$1" && find . -mindepth 1 -printf '%P\t%y\t%m\t%U:%G\n' | LC_ALL=C sort | while IFS=$'\t' read -r p y m o; do
        printf '%s\t%s\t%s\t%s\t%s\n' "$p" "$y" "$m" "$o" "$([[ $y == f ]] && md5sum < "$p" | cut -d' ' -f1 || echo -)"
    done)
}
# probe_runs <container>  -> running, or what it is instead
probe_runs() { docker inspect -f '{{if .State.Running}}{{if .State.Restarting}}restarting{{else}}running{{end}}{{else}}{{.State.Status}} {{.State.ExitCode}}{{end}}' "$1" 2>/dev/null || echo 'not there'; }
# probe_make <container>  -> Unraid's own way from a user template to a container (what «Apply» does), then started
probe_make() {
    /usr/local/emhttp/plugins/dynamix.docker.manager/scripts/rebuild_container "$1" < /dev/null > /dev/null 2>&1
    docker inspect "$1" >/dev/null 2>&1 && docker start "$1" >/dev/null 2>&1
}

# The stack comes up by the real «docker compose», which lies beside this file (dead-compose.sh). Neither test server has it, and the
# user of a stack does. Its own settings stay in the test's folder too. The compose file is written as JSON, which is YAML too.
stack_up() {        # <folder with compose.yaml and .env>  -> «docker compose»; 1: a file is missing or it did not come up, and why
    local d=$1 t o; t=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
    [[ -f $d/compose.yaml && -f $d/.env ]] || { echo "no compose.yaml or no .env in $d"; return 1; }
    [[ -x $t/docker-compose ]] || { echo 'the test has no docker compose here'; return 1; }
    o=$(cd "$d" && DOCKER_CONFIG=$t/compose-home timeout 300 "$t/docker-compose" --progress plain up -d < /dev/null 2>&1) || { echo "${o##*$'\n'}" | cut -c1-200; return 1; }
    echo 'docker compose'
}
stack_down() { docker rm -f "$FRONT" "$BACK" >/dev/null 2>&1; docker network inspect "$LAN" >/dev/null 2>&1 && docker network rm "$LAN" >/dev/null; ! docker network inspect "$LAN" >/dev/null 2>&1; }
