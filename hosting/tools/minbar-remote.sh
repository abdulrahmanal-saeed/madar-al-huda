#!/usr/bin/env bash
# Only run in the protected deployment jobs. Never receive commands from a feed.
set -euo pipefail
umask 077
[[ "$HOST" =~ ^[a-zA-Z0-9.-]+$ && "$SSH_USER" =~ ^[a-zA-Z0-9_-]+$ ]]
key=$(mktemp)
known=$(mktemp)
trap 'rm -f "$key" "$known"' EXIT
printf '%s\n' "$KEY" | tr -d '\r' > "$key"
unset KEY
ssh-keyscan -T 15 -p 65002 -t ed25519 "$HOST" > "$known"
fingerprint=$(ssh-keygen -E sha256 -lf "$known" | awk '{print $2}' | sort -u)
test "$fingerprint" = 'SHA256:4bu/oKsT8DDL7MCC81qLK+ZdKYS8XFne24v/qd13dfs'
remote() {
    ssh -i "$key" -p 65002 -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes \
        -o "UserKnownHostsFile=$known" -o ConnectTimeout=15 "$SSH_USER@$HOST" \
        "php ~/domains/quran.abdulrahmanalsaeed.com/public_html/admin/minbar-sync.php $1"
}
case "$1" in
    enabled)
        sources=$(remote enabled)
        case "$sources" in ''|ae|eg|'ae eg') ;; *) exit 2 ;; esac
        printf 'sources=%s\n' "$sources" >> "$GITHUB_OUTPUT"
        ;;
    import)
        test -n "$PAYLOAD"
        printf '%s' "$PAYLOAD" | base64 -d | gzip -dc | head -c 2000001 | remote import
        ;;
    *) exit 2 ;;
esac
