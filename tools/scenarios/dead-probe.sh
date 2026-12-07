# The looks at the apps of the release test «server dead» (README.md, «Server dead»), sourced by dead-old.sh and dead-new.sh:
# the same question is asked on both servers, and the answers are compared on the Mac (dead-compare.mjs). Nothing here judges.

readonly WEB=uso-dead-web DB=uso-dead-db PG=uso-dead-pg NODUMP=uso-dead-nodump OFF=uso-dead-off
readonly STACK=uso-dead-stack FRONT=uso-dead-front BACK=uso-dead-back LAN=uso-dead-lan      # a compose project, its two services, its network
readonly AIMG=alpine:latest DIMG=mariadb:11
readonly PSRC=ghcr.io/immich-app/postgres:14-vectorchord0.3.0-pgvectors0.2.0    # the Postgres both servers have …
readonly PIMG=uso-dead-postgres:14                                              # … under a name that isn't Immich's: the office has a way of its own for that
readonly VMX=uso-dead-vm                               # the VM that boots (dead-vm.sh); part of a run when its disk was built
readonly WEBPORT=18089 STACKPORT=18090

# probe_kind <app>  -> what it is: web | stack | mariadb | postgres
probe_kind() { case $1 in "$WEB") echo web ;; "$STACK") echo stack ;; "$DB") echo mariadb ;; "$PG"|"$NODUMP") echo postgres ;; esac; }
# probe_bases <app>  -> its databases. «more» is made by hand beside the one the template names, as on a server several apps share
probe_bases() { case $1 in "$DB") echo dead more ;; "$PG"|"$NODUMP") echo dead ;; esac; }
# probe_files_of <app>  -> its folder whose files no program changes: compared file by file
probe_files_of() { case $1 in "$WEB") echo www ;; "$STACK") echo data ;; "$DB"|"$PG") echo notes ;; esac; }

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

# The stack: its file is written as JSON, which is YAML too, so that jq can read it where the server has no «docker compose»
# (neither test server has it). stack_up then does what «docker compose up -d» would do with this one file: the .env beside it, the
# network, the containers with compose's own labels. It says which of the two it was: the report names it.
stack_labels() { printf -- '--label\ncom.docker.compose.%s\n' "project=$STACK" "project.working_dir=$1" "project.config_files=$1/compose.yaml" "service=$2" 'container-number=1' 'oneoff=False'; }
stack_up() {        # <folder with compose.yaml and .env>  -> «docker compose» or «stand-in»; 1: a file is missing or it did not come up
    local d=$1 f s a
    [[ -f $d/compose.yaml && -f $d/.env ]] || { echo "no compose.yaml or no .env in $d"; return 1; }
    if docker compose version >/dev/null 2>&1; then (cd "$d" && docker compose up -d < /dev/null >/dev/null 2>&1) || return 1; echo 'docker compose'; return 0; fi
    f=$(stack_read "$d") || { echo 'the compose file can not be read'; return 1; }
    while IFS= read -r s; do docker network inspect "$s" >/dev/null 2>&1 || docker network create --label "com.docker.compose.project=$STACK" "$s" >/dev/null || return 1; done < <(jq -r '.networks[].name' <<< "$f")
    while IFS= read -r s; do
        mapfile -t a < <(stack_labels "$d" "$s"; jq -r --arg s "$s" '. as $all | .services[$s] | "--name", .container_name, "--network", $all.networks[.networks[0]].name, "--network-alias", $s,
            ((.environment // {}) | to_entries[] | "-e", "\(.key)=\(.value)"), ((.ports // [])[] | "-p", .), ((.volumes // [])[] | "-v", .), .image, .command[]' <<< "$f")
        docker run -d "${a[@]}" < /dev/null >/dev/null 2>&1 || { echo "the service $s did not start"; return 1; }
    done < <(jq -r '.services | to_entries | sort_by(.value.depends_on // [] | length) | .[].key' <<< "$f")
    echo 'stand-in'
}
# stack_read <folder>  -> the compose file as JSON, each ${NAME} replaced from .env; a name .env does not have: 1
stack_read() {
    jq -e --rawfile env "$1/.env" '($env | split("\n") | map(select(test("^[A-Z_]+=")) | capture("^(?<key>[A-Z_]+)=(?<value>.*)$")) | from_entries) as $e
        | walk(if type == "string" then gsub("\\$\\{(?<n>[A-Z_]+)\\}"; $e[.n] // error("no \(.n) in .env")) else . end)' "$1/compose.yaml" 2>/dev/null
}
stack_down() { docker rm -f "$FRONT" "$BACK" >/dev/null 2>&1; docker network inspect "$LAN" >/dev/null 2>&1 && docker network rm "$LAN" >/dev/null; ! docker network inspect "$LAN" >/dev/null 2>&1; }
