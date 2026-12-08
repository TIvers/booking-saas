#!/usr/bin/env bash
set -euo pipefail

read -r -s -p 'Telegram bot token: ' token
printf '\n'
token=${token%$'\r'}

if [[ -z "$token" ]]; then
    printf 'A bot token is required.\n' >&2
    exit 2
fi

trap 'unset token' EXIT

response="$(
    printf 'url = "https://tg.iversdev.online/bot%s/getMe"\n' "$token" |
        curl --config - --silent --show-error --max-time 15
)"

printf '%s' "$response" | php -r '
$payload = json_decode(stream_get_contents(STDIN), true);
if (!is_array($payload) || ($payload["ok"] ?? false) !== true || !is_array($payload["result"] ?? null)) {
    fwrite(STDERR, "Proxy check failed: Telegram did not confirm the bot token.\n");
    exit(1);
}

$username = $payload["result"]["username"] ?? null;
$id = $payload["result"]["id"] ?? null;
if (!is_string($username) || !is_numeric($id)) {
    fwrite(STDERR, "Proxy check failed: Telegram returned incomplete bot details.\n");
    exit(1);
}

printf("Proxy OK: @%s (bot id %s)\n", $username, (string) $id);
'
