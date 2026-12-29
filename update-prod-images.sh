#!/bin/bash

# Brings the third-party images on the production server (Traefik, Postgres,
# Redis, memcached, nginx) up to the newest build of the tags named in
# docker-compose.prod.yml. deploy-prod.sh never pulls them, so without this they
# stay as old as the day they were first downloaded.
#
#   ./update-prod-images.sh          show what is outdated, ask, then update
#   ./update-prod-images.sh --check  only show what is outdated; changes nothing
#
# The site is briefly unavailable during an update. If the site does not come
# back, the previous images are put back automatically.
#
# This follows a tag, it does not move to another one: once a release line such
# as traefik:v3.6 stops getting fixes, the tag itself has to be raised in
# docker-compose.prod.yml. The app and musescore images are not handled here;
# build-prod-image.sh and deploy-prod.sh replace those.

set -euo pipefail

if [ -f .env.deploy ]; then
    source .env.deploy
else
    echo "Error: .env.deploy not found."
    exit 1
fi

DEPLOY_SERVER=${DEPLOY_SERVER:-cantores.hu}
DEPLOY_PORT=${DEPLOY_PORT:-22}
DEPLOY_USER=${DEPLOY_USER:-briff}
DEPLOY_REMOTE_PATH=${DEPLOY_REMOTE_PATH:-/home/briff/creshu-app}
SSH_KEY_PATH=${SSH_KEY_PATH:-~/.ssh/deploy}
HEALTH_URL=${HEALTH_URL:-https://cantores.hu/up}

CHECK_ONLY=0
case "${1:-}" in
    "") ;;
    --check) CHECK_ONLY=1 ;;
    *)
        echo "Usage: $0 [--check]"
        exit 1
        ;;
esac

SSH=(ssh -p "$DEPLOY_PORT")
if [ -f "$SSH_KEY_PATH" ]; then
    SSH+=(-i "$SSH_KEY_PATH")
fi

# Runs the script below on the server: remote check | remote apply <service=digest>...
remote() {
    "${SSH[@]}" "$DEPLOY_USER@$DEPLOY_SERVER" \
        "bash -s -- $(printf '%q ' "$DEPLOY_REMOTE_PATH" "$HEALTH_URL" "$@")" <<'REMOTE'
set -euo pipefail
cd "$1"
HEALTH_URL=$2
MODE=$3
shift 3

export APP_DOMAIN=cantores.hu
COMPOSE=(docker compose -f docker-compose.prod.yml --env-file .env.prod)

# Traefik goes last, so that everything behind it is ready when it returns.
SERVICES=(maintenance memcached redis database traefik)
# These hold connections to the database and Redis.
CLIENTS=(app queue musescore scheduler)

container() { "${COMPOSE[@]}" ps -q "$1"; }
image_name() { docker inspect -f '{{.Config.Image}}' "$(container "$1")"; }
image_id() { docker inspect -f '{{.Image}}' "$(container "$1")"; }
pinned() { local name; name=$(image_name "$1"); echo "${name%:*}@${TARGET[$1]}"; }
codename() { docker run --rm --network none --entrypoint sh "$1" -c '. /etc/os-release; echo "$VERSION_CODENAME"'; }

check() {
    local service name published digests
    for service in "${SERVICES[@]}"; do
        name=$(image_name "$service")
        published=$(docker buildx imagetools inspect "$name" | awk '$1 == "Digest:" && !found++ { print $2 }')
        if [ -z "$published" ]; then
            echo "Could not look up $name" >&2
            return 1
        fi
        digests=$(docker image inspect -f '{{json .RepoDigests}}' "$(image_id "$service")")
        if [[ "$digests" == *"$published"* ]]; then
            echo "current $service $name"
        else
            echo "outdated $service $name $published"
        fi
    done
}

artisan() { docker exec "$(container app)" php artisan "$@"; }

start_service() { "${COMPOSE[@]}" up -d --no-deps --pull never --wait --wait-timeout 120 "$1"; }

site_answers() {
    local attempt
    for attempt in {1..30}; do
        if curl -fsS -m 10 -o /dev/null "$HEALTH_URL" 2>/dev/null; then
            return 0
        fi
        sleep 2
    done
    return 1
}

resume_clients() {
    local id
    if [ "$PAUSED" = 1 ]; then
        # Octane workers keep their connections open, so the app starts afresh.
        docker restart "$(container app)" >/dev/null
        for id in "${WORKERS[@]}"; do
            docker start "$id" >/dev/null
        done
        for _ in {1..20}; do
            if artisan up; then
                PAUSED=0
                return 0
            fi
            sleep 3
        done
        return 1
    fi
}

# Also reached when the SSH connection drops half way.
undo_unless_finished() {
    local service
    if [ "$FINISHED" = 1 ]; then
        return
    fi
    set +e
    echo "❌ The update did not work. Putting the previous images back..."
    for service in "${CHANGED[@]}"; do
        docker tag "${OLD_ID[$service]}" "${NAME[$service]}"
        start_service "$service"
    done
    resume_clients
    if site_answers; then
        echo "   ✅ The site is back on the previous images."
    else
        echo "   ❌ The site is still not answering at $HEALTH_URL. Look at it now."
    fi
    if [ -n "$BACKUP" ]; then
        echo "   A database backup was kept on the server: $BACKUP"
    fi
    exit 1
}

apply() {
    local service item id
    declare -gA TARGET=() OLD_ID=() NAME=()
    CHANGED=() WORKERS=() PAUSED=0 FINISHED=0 BACKUP=""

    for item in "$@"; do
        TARGET[${item%%=*}]=${item#*=}
    done

    # Everything that can fail without touching the site comes first. Pulling by
    # digest leaves the tags alone, so a later deploy cannot pick up an image
    # from an update that was abandoned here.
    echo "1. Downloading images..."
    for service in "${!TARGET[@]}"; do
        NAME[$service]=$(image_name "$service")
        OLD_ID[$service]=$(image_id "$service")
        docker pull -q "$(pinned "$service")"
    done

    if [ -n "${TARGET[database]:-}" ]; then
        # Another Debian release sorts text differently, which silently breaks
        # existing indexes on text columns until they are rebuilt.
        local old new
        old=$(codename "${OLD_ID[database]}")
        new=$(codename "$(pinned database)")
        if [ "$old" != "$new" ]; then
            echo "❌ The new database image moves from Debian $old to $new, which needs a REINDEX."
            echo "   Nothing was changed. Name the $old variant of the tag in docker-compose.prod.yml instead."
            exit 1
        fi

        echo "2. Backing up the database..."
        umask 077
        BACKUP="$PWD/before-image-update-$(date +%Y%m%d-%H%M%S).dump"
        docker exec "$(container database)" sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > "$BACKUP"
        docker exec -i "$(container database)" pg_restore --list < "$BACKUP" >/dev/null
    fi

    trap '' PIPE
    trap 'exit 1' HUP INT TERM
    trap undo_unless_finished EXIT

    echo "3. Replacing containers..."
    if [ -n "${TARGET[database]:-}${TARGET[redis]:-}" ]; then
        PAUSED=1
        artisan down
        for service in "${CLIENTS[@]}"; do
            if [ "$service" != app ]; then
                id=$(container "$service")
                if [ -n "$id" ]; then
                    WORKERS+=("$id")
                fi
            fi
        done
        if [ ${#WORKERS[@]} -gt 0 ]; then
            docker stop -t 60 "${WORKERS[@]}" >/dev/null
        fi
    fi

    for service in "${SERVICES[@]}"; do
        if [ -n "${TARGET[$service]:-}" ]; then
            # A name of its own keeps the old image safe from 'docker image prune'.
            docker tag "${OLD_ID[$service]}" "creshu-previous:$service"
            CHANGED+=("$service")
            docker tag "$(pinned "$service")" "${NAME[$service]}"
            start_service "$service"
        fi
    done
    resume_clients

    echo "4. Waiting for the site to answer..."
    site_answers
    FINISHED=1

    if [ -n "$BACKUP" ]; then
        rm -f "$BACKUP"
    fi
    echo "✅ Updated: ${CHANGED[*]}"
    echo "   The previous images stay on the server as creshu-previous:<service> until the next update."
}

# Nothing may read stdin: it is this script.
"$MODE" "$@" </dev/null
REMOTE
}

echo "=== Third-party images on $DEPLOY_SERVER ==="
REPORT=$(remote check)
UPDATES=()
while read -r state service name digest; do
    if [ "$state" = outdated ]; then
        echo "   ⬆️  $service ($name) has a newer image"
        UPDATES+=("$service=$digest")
    else
        echo "   ✅ $service ($name) is up to date"
    fi
done <<< "$REPORT"

if [ ${#UPDATES[@]} -eq 0 ] || [ $CHECK_ONLY -eq 1 ]; then
    exit 0
fi

echo
read -p "Update these now? The site will be briefly unavailable. (y/n) " -n 1 -r
echo
if [[ ! $REPLY =~ ^[Yy]$ ]]; then
    echo "Nothing was changed."
    exit 0
fi

remote apply "${UPDATES[@]}"
