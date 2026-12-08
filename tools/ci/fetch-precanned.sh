#!/usr/bin/env bash
#
# Downloads Combodo's "Predefined response models" (precanned-replies) and the
# module it depends on (email-reply), for the example pack's job: the pack has a
# tool over PrecannedReply, and without the class its tests skip every case.
#
# Both are AGPL-3.0 and public. Nothing here is committed or shipped: they are
# downloaded onto a throwaway instance. Pinned by commit, the one behind the
# release tag named beside it, so a run does not change under us; raise both by
# hand when Combodo releases.
#
# Usage: tools/ci/fetch-precanned.sh <destination>
#        then: EXTRA_EXTENSIONS_DIR=<destination> tools/ci/install-itop.sh
#
# @copyright   Copyright (C) 2026 Altioo
# @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later

set -euo pipefail

DEST=${1:?usage: fetch-precanned.sh <destination>}

# module code, commit
while read -r CODE SHA; do
  rm -rf "${DEST:?}/$CODE"
  mkdir -p "$DEST/$CODE"
  curl -fsSL "https://github.com/Combodo/$CODE/archive/$SHA.tar.gz" | tar -xz -C "$DEST/$CODE" --strip-components=1
  test -f "$DEST/$CODE/module.$CODE.php" || { echo "::error::$CODE at $SHA is not a module"; exit 1; }
  echo "$CODE $SHA"
done <<'PINS'
precanned-replies 0ccfec248491387bae548aa2997053a7003b5c88
email-reply 2d48b862a444dff254033a85252fe6590f6e7f6f
PINS
# precanned-replies 1.4.1, email-reply 1.5.0
