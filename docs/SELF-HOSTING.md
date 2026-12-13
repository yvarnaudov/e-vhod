# Инсталация на собствен сървър

Тази страница е за всеки, който иска да пусне еВход на свой сървър, например фирма за управление, сдружение или община. Нужни са само Docker, файлът `docker-compose.yml` и `.env` с три реда. Не се изгражда нищо: готовият имидж се тегли от ghcr.io.

> English summary: Docker with Compose, a domain and an HTTPS reverse proxy. Download `deploy/docker-compose.yml`, write a `.env` next to it with `APP_DOMAIN`, `APP_KEY` and `DB_PASSWORD` (every other setting has a default in the image; .env holds only what you change), then `docker compose up -d --wait`. The app migrates the database itself when it starts. One image (FrankenPHP: web server and PHP together) is published on ghcr.io for every version; no build, no git clone.

## Какво ви трябва

- Linux сървър с **Docker** и **Docker Compose v2**. Достатъчни са 2 GB RAM за десетки сгради.
- **Домейн** (например `evhod.example.bg`), насочен към сървъра.
- **HTTPS обратен прокси** на същия сървър, например Caddy, Nginx Proxy Manager или Traefik. HTTPS е задължителен: приложението за телефон (PWA) и push известията не работят без него.
- По желание: **SMTP** за имейли (покани, напомняния, съобщения).

## 1. Изтеглете compose файла

```sh
mkdir evhod && cd evhod
curl -fsSLO https://raw.githubusercontent.com/yvarnaudov/e-vhod/main/deploy/docker-compose.yml
```

## 2. Запишете настройките в `.env`

```sh
cat > .env <<EOF
APP_DOMAIN=evhod.example.bg
APP_KEY=base64:$(openssl rand -base64 32)
DB_PASSWORD=$(openssl rand -hex 16)
EOF
chmod 600 .env
```

Сменете домейна с вашия. Ключът и паролата се генерират в момента. Всичко останало има стойност по подразбиране в имиджа. В `.env` пишете само това, което искате да промените. **Пазете копие на `.env` извън сървъра:** без `APP_KEY` криптираните данни не могат да се прочетат, а без `DB_PASSWORD` не можете да влезете в базата.

Най-честите неща, които хората променят:

| Променлива | За какво |
|---|---|
| `EVHOD_VERSION` | Коя версия да работи, например `0.1.6`. По подразбиране `latest`, най-новата. За production е по-спокойно да фиксирате версия. |
| `APP_PORT` | Порт, на който слуша приложението (по подразбиране `8087`). Проксито пренасочва към него. |
| `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Изпращане на имейли. Без тях писмата само се записват в лога. |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` | Push известия на телефона (вижте стъпка 6). |
| `EVERYTHING_FREE=false` | Включва ограниченията по планове, ако искате да ги ползвате. По подразбиране всичко е включено за всички. |

След промяна в `.env` пуснете `docker compose up -d --wait`: контейнерите се създават наново с новите стойности. Ако в стойност има `$`, оградете я с единични кавички: `MAIL_PASSWORD='a$b'`.

## 3. Стартирайте

```sh
docker compose up -d --wait
```

Първият път Docker тегли имиджа. Базата данни се подготвя сама: при всяко стартиране приложението пуска миграциите, преди да започне да отговаря. `--wait` чака всички контейнери да минат проверката си за здраве: `app`, `queue`, `scheduler`, `mysql` и `redis`. `queue` и `scheduler` трябва да работят винаги. Те изпращат писмата и начисляват месечните такси.

## 4. HTTPS прокси

Пренасочете домейна към `http://127.0.0.1:8087` (или към вашия `APP_PORT`).

**Caddy** (сам взема сертификат от Let's Encrypt):
```
evhod.example.bg {
    reverse_proxy 127.0.0.1:8087
}
```

**Nginx Proxy Manager:** scheme `http`, forward към адреса на сървъра и порт 8087, Let's Encrypt, *Force SSL*. В *Advanced* добавете `client_max_body_size 32m;`, защото документите са до 10 MB.

Контейнерът `app` насочва собствения домейн към този сървър (`extra_hosts` в `docker-compose.yml`). Затова проксито трябва да слуша на 443 **на същата машина**. Затворете `APP_PORT` за достъп отвън с firewall.

## 5. Първи администратор

Регистрирайте се на `https://<домейн>/app/register`, после:

```sh
docker compose exec app php artisan platform:make-admin вие@example.bg
```

Така получавате достъп до `/app/admin`, където се виждат всички организации. Всяка организация (домоуправител, фирма, сдружение) се създава сама при регистрация. Демо данни **не** се създават в production.

## 6. Push известия (по желание)

```sh
docker compose exec app php artisan webpush:vapid
```

Командата отпечатва двата реда за `.env`. Добавете ги и пуснете отново `up -d --wait`. Може и наведнъж: `docker compose exec -T app php artisan webpush:vapid | grep ^VAPID_ >> .env`. Генерирайте ги **само веднъж**: нова двойка ключове изключва всички абонирани телефони.

## Обновяване

Направете резервно копие **преди** обновяване. Ако сте фиксирали версия, сменете `EVHOD_VERSION` в `.env`. После:

```sh
curl -fsSLO https://raw.githubusercontent.com/yvarnaudov/e-vhod/main/deploy/docker-compose.yml
docker compose pull
docker compose up -d --wait
```

Първият ред взема новия compose файл, ако версията е променила настройка или услуга. Вашият `.env` остава същият. Миграциите към новата версия минават сами при стартиране. Списъкът с версиите е в [Releases](https://github.com/yvarnaudov/e-vhod/releases).

## Резервни копия

Скриптовете са в папка `deploy/` на хранилището: изтеглете `backup.sh` и `restore.sh` до `docker-compose.yml` по същия начин като в стъпка 1.

Не може да се възстанови нищо друго освен базата (том `evhod_mysql`) и качените файлове (том `evhod_storage`). Redis пази само опашки и сесии.

```sh
sh backup.sh                                   # → /var/backups/evhod/db-<дата>.sql.gz и files-<дата>.tar.gz
BACKUP_DIR=/mnt/disk/evhod KEEP_DAYS=30 sh backup.sh
```

**Криптирайте ги:** копията съдържат личните данни на всички. Създайте ключ с [age](https://github.com/FiloSottile/age) на **своя** компютър: `age-keygen -o evhod-backup.key`. Пазете частния ключ извън сървъра, защото без него копията не се отварят. На сървъра подайте само публичния ключ (`age1…`) и пуснете копието всяка нощ с cron:

```cron
15 4 * * * BACKUP_AGE_RECIPIENT=age1… sh /път/до/evhod/backup.sh >> /var/log/evhod-backup.log 2>&1
```

**Копие на същия диск не пази от загуба на диска.** Синхронизирайте папката другаде, например с `rclone sync /var/backups/evhod remote:evhod-backups`. Пазете извън сървъра и `APP_KEY`, `DB_PASSWORD` и VAPID ключовете.

**Възстановяване** (на нов сървър първо стъпки 1–3 със същия `.env`):

```sh
sh restore.sh /var/backups/evhod/db-<дата>.sql.gz /var/backups/evhod/files-<дата>.tar.gz
# криптирани: BACKUP_AGE_IDENTITY=/сигурно/място/evhod-backup.key sh restore.sh db-….sql.gz.age files-….tar.gz.age
```

Скриптът иска да напишете `restore`, спира приложението, зарежда базата и файловете и пуска миграциите. Изпробвайте възстановяването веднъж, преди да ви потрябва.

## Проверка и проблеми

```sh
docker compose ps                 # всички трябва да са "healthy"
docker compose logs -f app queue  # логове
```
Не пристигат имейли? Проверете `MAIL_*` и дали `queue` работи. Не се начисляват такси? Проверете дали `scheduler` работи.

## Лични данни

Ако пуснете своя инсталация за други хора, **вие сте администратор на личните данни** в нея: имена, обекти, задължения. Нужни са ви политика за поверителност (шаблонът е на `/app/privacy`, редактирайте го), защитен сървър и резервни копия. Правилата по ЗУЕС в системата не са проверени от юрист. Вижте предупреждението в [README](../README.md).

## Собствено име или промени в кода

Имиджът е с име „еВход“. Ако искате друго име или собствени промени, клонирайте хранилището и изградете имиджа сами: `APP_IMAGE=evhod:moj docker compose -f deploy/docker-compose.yml build app`.
