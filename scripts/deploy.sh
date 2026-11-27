#!/bin/bash

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
SRC="$(dirname "$SCRIPT_DIR")"
# Sets KEY and SERVER from --env staging|prod (default staging).
. "$SCRIPT_DIR/deploy-target.sh"
DEST="/var/www/html/sites/all/modules/myapi"
TMP="~/myapi_upload"

echo "Subiendo archivos al servidor..."

ssh -i "$KEY" "$SERVER" "mkdir -p $TMP"

scp -i "$KEY" "$SRC/myapi.info"    "${SERVER}:${TMP}/"
scp -i "$KEY" "$SRC/myapi.install" "${SERVER}:${TMP}/"
scp -i "$KEY" "$SRC/myapi.module"  "${SERVER}:${TMP}/"
scp -i "$KEY" -r "$SRC/includes"   "${SERVER}:${TMP}/"
scp -i "$KEY" -r "$SRC/resources"  "${SERVER}:${TMP}/"
# Vendored libraries shipped inside the module (TCPDF, SPEC 139).
scp -i "$KEY" -r "$SRC/lib"        "${SERVER}:${TMP}/"
# Assets of the back-office reservation calendar (SPEC 47). They are loaded
# with drupal_add_css()/drupal_add_js() and not declared in myapi.info, so
# nothing fails at cache clear when they are missing: the page just renders
# unstyled.
scp -i "$KEY" -r "$SRC/css"        "${SERVER}:${TMP}/"
scp -i "$KEY" -r "$SRC/js"         "${SERVER}:${TMP}/"
# Static assets (module logo, SPEC 54). Same reasoning as css/js: read at
# runtime via drupal_get_path(), not declared in myapi.info.
scp -i "$KEY" -r "$SRC/assets"     "${SERVER}:${TMP}/"

echo "Copiando al directorio de Drupal y limpiando cache..."

ssh -i "$KEY" "$SERVER" "
  sudo mkdir -p $DEST
  sudo cp $TMP/myapi.info    $DEST/
  sudo cp $TMP/myapi.install $DEST/
  sudo cp $TMP/myapi.module  $DEST/
  sudo cp -r $TMP/includes   $DEST/
  sudo cp -r $TMP/resources  $DEST/
  sudo cp -r $TMP/lib        $DEST/
  sudo cp -r $TMP/css        $DEST/
  sudo cp -r $TMP/js         $DEST/
  sudo cp -r $TMP/assets     $DEST/
  sudo chown -R www-data:www-data $DEST
  # scp -r can land the directories as 700. drush run as any user other than
  # www-data then cannot load MyapiHtmlMailSystem, and the mailsystem module
  # wipes every myapi_* key from mail_system and resets default-system to
  # DefaultMailSystem (no sendmail on the server: every mail fails).
  # This walks the whole tree, so it covers lib/ (vendored TCPDF, SPEC 139).
  sudo find $DEST -type d -exec chmod 755 {} +
  sudo find $DEST -type f -exec chmod 644 {} +
  rm -rf $TMP
  cd /var/www/html && sudo -u www-data drush updb -y && sudo -u www-data drush cc all
"

echo "Deploy completado en $DEPLOY_ENV: $SITE_URL"
