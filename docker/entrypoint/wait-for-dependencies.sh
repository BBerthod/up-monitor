#!/bin/sh
# Waits for the database and Redis, then execs the given command.
#
# Supervisor starts the queue workers through this script: after a host reboot the
# container can come up before its database, and a worker that dies at boot exhausts
# startretries and stays FATAL until someone restarts it by hand.
#
# There is no overall deadline on purpose. Each attempt is capped so a connection that
# hangs cannot stall the loop. Supervisor reports RUNNING while this script waits.

until timeout 10 php /var/www/html/artisan dependencies:check; do
    echo "wait-for-dependencies: not ready, retrying in 5s: $*"
    sleep 5
done

exec "$@"
