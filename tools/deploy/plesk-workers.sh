#!/usr/bin/env bash
# Traitements en arrière-plan sur Plesk, sans accès root (docs/exploitation.md §1 : worker, outbox-relay, scheduler).
# À lancer CHAQUE MINUTE par une tâche planifiée DE L'ABONNEMENT (Sites Web et domaines → trouvemoi.pro → Tâches
# planifiées ; utilisateur système de l'abonnement, jamais root ni www-data) :
#   * * * * * bash /var/www/vhosts/trouvemoi.pro/httpdocs/tools/deploy/plesk-workers.sh
# Jamais par `crontab -e` en SSH : Plesk réécrit la crontab de l'utilisateur depuis sa propre liste et l'effacerait.
# Chaque processus tient un verrou (flock) : jamais deux instances ; s'il s'arrête (fin de --time-limit, plantage,
# `messenger:stop-workers` au déploiement), la minute suivante le relance sur le code à jour.
set -u
cd "$(dirname "$0")/../.." || exit 1

# Même PHP que le déploiement (tools/deploy/production-remote.sh) : PHP >= 8.4.1 de Plesk.
for v in $(ls /opt/plesk/php 2>/dev/null | sort -rV); do
  if [ -x "/opt/plesk/php/$v/bin/php" ] && "/opt/plesk/php/$v/bin/php" -r 'exit(PHP_VERSION_ID >= 80401 ? 0 : 1);'; then
    PHP="/opt/plesk/php/$v/bin/php"; break
  fi
done
PHP="${PHP:-php}"

mkdir -p var/log var/run

start() {
  local name=$1; shift
  local log="var/log/$name.log"
  # Journal borné : au-delà de 20 Mo, l'ancien est gardé une fois (.1) puis écrasé.
  if [ -f "$log" ] && [ "$(stat -c %s "$log")" -gt 20971520 ]; then mv -f "$log" "$log.1"; fi
  flock -n "var/run/$name.lock" nohup "$PHP" -d memory_limit=512M bin/console "$@" --no-interaction >>"$log" 2>&1 </dev/null &
}

start worker messenger:consume async_priority stripe_webhooks file_scan async search_index --time-limit=3600 --memory-limit=256M
# Analyse antivirus des fichiers déposés (photos de la demande, avatar, justificatifs…) dans son propre processus : une
# photo n'attend jamais derrière une série d'e-mails ou d'indexations, elle s'affiche quelques secondes après l'envoi.
start worker-files messenger:consume file_scan --time-limit=3600 --memory-limit=256M
start outbox-relay app:outbox:relay --time-limit=3600
start scheduler messenger:consume scheduler_default --time-limit=3600 --memory-limit=256M
