#!/bin/bash

set -euo pipefail

cd "$(dirname "$0")"

echo "Aguardando o banco de dados..."
docker compose up -d --wait database

echo ""
echo "Contas sem edições encontradas:"
echo ""

docker compose run --rm --no-deps mediawiki \
  php maintenance/run.php removeUnusedAccounts --ignore-touched 0

echo ""
read -r -p "Deseja excluir essas contas? [s/N] " confirm

if [[ "$confirm" =~ ^[sS]$ ]]; then
  docker compose run --rm --no-deps mediawiki \
    php maintenance/run.php removeUnusedAccounts --ignore-touched 0 --delete

  echo ""
  echo "Limpeza concluída."
else
  echo "Operação cancelada."
fi
