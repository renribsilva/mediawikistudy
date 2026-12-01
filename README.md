MediaWiki — Servidor Docker + Tailscale Funnel

Servidor: renato-servidor
Administrador: renato
Projeto: MediaWiki
Data da documentação: 01/12/2026

1. Arquitetura

O MediaWiki é executado em um container Docker, utilizando MariaDB como banco de dados.

A publicação na internet é feita pelo Tailscale Funnel, sem necessidade de abrir portas no roteador.

text
INTERNET
|
|
TAILSCALE FUNNEL
|
HTTPS / 443
|
|
127.0.0.1:8080
|
DOCKER SERVER
|
+--------+--------+
| |
MEDIAWIKI MARIADB
Porta 80 Porta 3306
| |
+--------+--------+
|
DADOS LOCAIS
|
~/Área de trabalho/SERVICES/mediawiki

1.1. Regras de acesso
Serviço Acesso
MediaWiki Público via HTTPS
MariaDB Somente rede interna Docker
SSH Notebook → Servidor via Tailscale
Porta 8080 Somente localhost
Porta 3306 Não publicada no host

O MariaDB não é exposto à internet.

2. Estrutura de diretórios

Diretório principal:

text
~/Área de trabalho/SERVICES/mediawiki/

Estrutura:

text
mediawiki/
│
├── README.md
├── compose.yaml
├── .env
├── LocalSettings.php
│
├── db/
│ └── Dados persistentes do MariaDB
│
├── images/
│ └── Imagens enviadas ao MediaWiki
│
└── backup/
├── database-AAAA-MM-DD.sql
└── files-AAAA-MM-DD.tar.gz

Todos os dados persistentes ficam fora dos containers.

Isso permite recriar os containers sem perder o conteúdo da wiki.

3. Docker Compose

Arquivo: compose.yaml

yaml
services:
mediawiki:
image: mediawiki:latest
container_name: mediawiki
restart: unless-stopped

    ports:
      - "127.0.0.1:8080:80"

    volumes:
      - ./images:/var/www/html/images
      - ./LocalSettings.php:/var/www/html/LocalSettings.php

    depends_on:
      database:
        condition: service_healthy

database:
image: mariadb:11.4
container_name: mediawiki-db
restart: unless-stopped

    environment:
      MARIADB_ROOT_PASSWORD: ${MARIADB_ROOT_PASSWORD}
      MARIADB_DATABASE: ${MARIADB_DATABASE}
      MARIADB_USER: ${MARIADB_USER}
      MARIADB_PASSWORD: ${MARIADB_PASSWORD}

    volumes:
      - ./db:/var/lib/mysql

    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 10
      start_period: 30s

Observação: o volume LocalSettings.php deve ser habilitado somente depois de salvar o arquivo gerado pelo instalador.

4. Credenciais

As credenciais do banco ficam no arquivo .env.

Exemplo da estrutura:

env
MARIADB_ROOT_PASSWORD=senha_gerada
MARIADB_DATABASE=mediawiki
MARIADB_USER=wikiuser
MARIADB_PASSWORD=senha_gerada

As senhas reais não devem ser colocadas nesta documentação.

Permissões recomendadas:

bash
chmod 600 .env
chmod 600 LocalSettings.php

O arquivo .env deve fazer parte dos backups protegidos.

Nunca publicar esse arquivo na internet ou em repositórios públicos.

5. Comandos Docker

Entrar no diretório:

bash
cd "$HOME/Área de trabalho/SERVICES/mediawiki"

Iniciar os serviços:

bash
docker compose up -d

Parar os serviços:

bash
docker compose stop

Reiniciar:

bash
docker compose restart

Verificar containers:

bash
docker compose ps

Visualizar logs:

bash
docker compose logs -f

Visualizar somente o MediaWiki:

bash
docker compose logs -f mediawiki

Visualizar somente o MariaDB:

bash
docker compose logs -f database

Atualizar imagens:

bash
docker compose pull
docker compose up -d

Importante: antes de atualizar o MediaWiki ou o MariaDB, fazer backup completo.

Não utilizar docker compose down -v, pois isso pode remover volumes Docker.

6. Testar o MediaWiki localmente

O MediaWiki está publicado somente no localhost do servidor.

Teste:

bash
curl -I http://127.0.0.1:8080

Resposta esperada:

text
HTTP/1.1 200 OK

Acesso local:

text
http://127.0.0.1:8080

A porta 8080 não deve ser publicada diretamente na rede local.

7. Tailscale Funnel

O Funnel é responsável por disponibilizar o MediaWiki publicamente via HTTPS.

Endereço público:

https://servidor.tailf574d3.ts.net

Configuração utilizada:

bash
tailscale funnel --bg 8080

Isso encaminha as requisições HTTPS recebidas pelo Funnel para:

text
http://127.0.0.1:8080

Verificar status:

bash
tailscale funnel status

Resultado esperado:

text
Funnel on:

https://servidor.tailf574d3.ts.net

|-- / proxy http://127.0.0.1:8080

O Funnel funciona independentemente das permissões de acesso SSH entre os dispositivos.

7.1. Autorização no arquivo de política

A política Tailscale possui:

json
"nodeAttrs": [
{
"target": ["100.80.25.28"],
"attr": ["funnel"]
}
],

O IP acima identifica o servidor autorizado a utilizar o Funnel.

Não remover essa autorização.

7.2. Testar acesso público

No servidor:

bash
curl -I https://servidor.tailf574d3.ts.net

Resposta esperada:

text
HTTP/2 200

8. Configuração especial do notebook

Existe uma particularidade na resolução DNS do Tailscale.

Com o Tailscale conectado, o notebook resolvia:

text
servidor.tailf574d3.ts.net
|
+-- 100.80.25.28

Esse é o IP privado Tailscale do servidor.

Como o notebook possui apenas autorização SSH na ACL, a conexão HTTPS direta pela rede privada era bloqueada.

A solução adotada foi fazer o notebook resolver o domínio para os endereços públicos do Funnel.

Arquivo:

text
/etc/hosts

Entradas adicionadas:

text
199.38.181.54 servidor.tailf574d3.ts.net
209.177.145.137 servidor.tailf574d3.ts.net

Esses endereços foram observados no teste de acesso público realizado em 01/12/2026.

Atenção: são endereços observados durante o diagnóstico, não uma garantia de IPs permanentes. Se o acesso deixar de funcionar, verificar novamente a resolução DNS pública e atualizar as entradas.

8.1. Verificar resolução

No notebook:

bash
getent ahostsv4 servidor.tailf574d3.ts.net

Resultado esperado:

text
199.38.181.54
209.177.145.137

Não deverá aparecer:

text
100.80.25.28

8.2. Testar HTTPS no notebook
bash
curl -4 -I https://servidor.tailf574d3.ts.net

Resultado esperado:

text
HTTP/2 200

O Firefox também deverá conseguir acessar:

https://servidor.tailf574d3.ts.net

Essa configuração permite manter simultaneamente:

Tailscale conectado para SSH.
MediaWiki acessível pelo Funnel público. 9. Configuração do MediaWiki

Endereço público:

text
https://servidor.tailf574d3.ts.net

Instalador:

text
https://servidor.tailf574d3.ts.net/mw-config/index.php

Configuração do banco:

Campo Valor
Tipo MariaDB / MySQL
Host database
Banco mediawiki
Usuário wikiuser
Senha MARIADB_PASSWORD do .env
Prefixo Vazio

O host do banco é database porque esse é o nome do serviço no Docker Compose.

Não utilizar localhost como endereço do banco.

9.1. LocalSettings.php

Depois da instalação, salvar o arquivo gerado pelo instalador em:

text
~/Área de trabalho/SERVICES/mediawiki/LocalSettings.php

Configuração do endereço público:

php
$wgServer = "https://servidor.tailf574d3.ts.net";

O arquivo precisa estar montado no container através do Docker Compose.

10. Backup do banco de dados

Diretório de backups:

text
~/Área de trabalho/SERVICES/mediawiki/backup

Gerar backup:

bash
cd "$HOME/Área de trabalho/SERVICES/mediawiki"

docker compose exec -T database sh -c \
'mariadb-dump -u root -p"$MARIADB_ROOT_PASSWORD" --single-transaction "$MARIADB_DATABASE"' \

> "backup/database-$(date +%F).sql"

Verificar:

bash
ls -lh backup/

10.1. Backup dos arquivos
bash
tar -czf "backup/files-$(date +%F).tar.gz" \
images LocalSettings.php .env

Esse backup inclui:

Imagens enviadas à wiki.
Configurações do MediaWiki.
Credenciais do banco.

Proteger os arquivos:

bash
chmod 600 backup/\*

Importante: os backups devem ser copiados periodicamente para outro dispositivo ou armazenamento externo. Uma cópia no próprio servidor não protege contra falhas físicas do disco.

11. Recuperação e manutenção

Se os containers pararem:

bash
docker compose up -d

Se o MediaWiki não responder:

bash
docker compose ps
docker compose logs --tail=100 mediawiki

Se o banco apresentar problemas:

bash
docker compose logs --tail=100 database

Testar porta local:

bash
curl -I http://127.0.0.1:8080

Verificar Funnel:

bash
tailscale funnel status

Verificar Tailscale:

bash
tailscale status

12. Segurança

Regras adotadas:

MariaDB não possui porta publicada no host.
MediaWiki só escuta em 127.0.0.1:8080.
Somente o MediaWiki é exposto pelo Funnel.
SSH permanece restrito pelas políticas Tailscale.
Senhas ficam no arquivo .env.
Configurações sensíveis ficam protegidas.
Backups devem ser mantidos fora do servidor.

O acesso público ao MediaWiki não significa que o banco de dados também esteja público.

13. Resumo dos endereços
    Recurso Endereço
    MediaWiki público https://servidor.tailf574d3.ts.net
    Instalador https://servidor.tailf574d3.ts.net/mw-config/index.php
    MediaWiki local http://127.0.0.1:8080
    MariaDB database:3306 (rede Docker)
    Diretório do projeto ~/Área de trabalho/SERVICES/mediawiki
    Backups ~/Área de trabalho/SERVICES/mediawiki/backup

Fim da documentação.
