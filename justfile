# just passes the recipe line, recipe name, and each argument directly to docker.
# For example, `just logs smtp` executes `docker compose logs smtp` on either OS.
set shell := ["docker"]
set positional-arguments

# Check the SMTP intake limit before starting the services in the background.
up: (compose "run" "--rm" "--no-deps" "-T" "--entrypoint" "php" "smtp" "artisan" "mail:parse" "--check-limit") (compose "up" "-d")

# Create the environment, build the images, and start the services.
init: _init-env build

build: (compose "build") up

down *args:
    @compose

restart *args:
    @compose

logs *args:
    @compose

ps *args:
    @compose

exec +args:
    @compose

# Interpolating the option terminator passes it to Docker verbatim.
# Forward any other Docker Compose command.
compose +args:
    @{{"--"}}

[unix]
[script("sh", "-eu")]
_init-env:
    docker run --rm --user "$(id -u):$(id -g)" -v "$PWD:/project" -w /project php:8.4-cli php deploy/init-env.php

[windows]
[extension(".cmd")]
[script("cmd.exe", "/d", "/c")]
_init-env:
    @docker run --rm -v "%CD%:/project" -w /project php:8.4-cli php deploy/init-env.php
