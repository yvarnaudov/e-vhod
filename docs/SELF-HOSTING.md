# Инсталация на собствен сървър

Тази страница е за всеки, който иска да пусне еВход на свой сървър, например фирма за управление, сдружение или община. Нужни са само Docker и файловете от папка `deploy/`.

> English summary: you need Docker with Compose, a domain and an HTTPS reverse proxy. Write `deploy/.env` with `deploy/make-env.sh`, then `docker compose -f deploy/docker-compose.yml build`, `up -d --wait` and `exec app php artisan migrate --force`. Details below.

## Какво ви трябва

- Linux сървър с **Docker** и **Docker Compose v2**. Достатъчни са 2 GB RAM за десетки сгради.
- **Домейн** (например `evhod.example.bg`), насочен към сървъра.
- **HTTPS обратен прокси** на същия сървър, например Caddy, Nginx Proxy Manager или Traefik. HTTPS е задължителен: приложението за телефон (PWA) и push известията не работят без него.
- По желание: **SMTP** за имейли (покани, напомняния, съобщения).

## 1. Изтеглете кода

```sh
git clone https://github.com/yvarnaudov/e-vhod.git
cd e-vhod
```

## 2. Генерирайте тайните

```sh
# APP_KEY: пазете го. Без него криптираните данни не могат да се прочетат.
docker run --rm php:8.4-cli php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'

# Парола за базата данни
openssl rand -hex 16
```

## 3. Запишете настройките

```sh
APP_DOMAIN=evhod.example.bg \
APP_KEY=base64:... \
DB_PASSWORD=... \
sh deploy/make-env.sh
```

Скриптът записва `deploy/.env`, единствения файл с настройки на production стека. Файлът не се добавя в git. По желание подайте и:

| Променлива | За какво |
|---|---|
| `APP_PORT` | Порт, на който слуша вътрешният nginx (по подразбиране `8087`). Проксито пренасочва към него. |
| `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Изпращане на имейли. Без тях писмата само се записват в лога. |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT_EMAIL` | Push известия на телефона (вижте стъпка 7). |
| `EVERYTHING_FREE=false` | Включва ограниченията по планове, ако искате да ги ползвате. По подразбиране всичко е включено за всички. |

Ако промените стойност, пуснете скрипта отново със същите `APP_KEY` и `DB_PASSWORD`.

## 4. Изградете и стартирайте

```sh
docker compose -f deploy/docker-compose.yml build app nginx
docker compose -f deploy/docker-compose.yml up -d --wait
docker compose -f deploy/docker-compose.yml exec -T app php artisan migrate --force
```

`--wait` чака всички контейнери да минат проверката си за здраве: `nginx`, `app`, `queue`, `scheduler`, `mysql` и `redis`. `queue` и `scheduler` трябва да работят винаги. Те изпращат писмата и начисляват месечните такси.

## 5. HTTPS прокси

Пренасочете домейна към `http://127.0.0.1:8087` (или към вашия `APP_PORT`).

**Caddy** (сам взема сертификат от Let's Encrypt):
```
evhod.example.bg {
    reverse_proxy 127.0.0.1:8087
}
```

**Nginx Proxy Manager:** scheme `http`, forward към адреса на сървъра и порт 8087, Let's Encrypt, *Force SSL*. В *Advanced* добавете `client_max_body_size 32m;`, защото документите са до 10 MB.

Контейнерът `app` насочва собствения домейн към този сървър (`extra_hosts` в `deploy/docker-compose.yml`). Затова проксито трябва да слуша на 443 **на същата машина**. Затворете `APP_PORT` за достъп отвън с firewall.

## 6. Първи администратор

Регистрирайте се на `https://<домейн>/app/register`, после:

```sh
docker compose -f deploy/docker-compose.yml exec app php artisan platform:make-admin вие@example.bg
```

Така получавате достъп до `/app/admin`, където се виждат всички организации. Всяка организация (домоуправител, фирма, сдружение) се създава сама при регистрация. Демо данни **не** се създават в production.

## 7. Push известия (по желание)

```sh
docker compose -f deploy/docker-compose.yml exec app php artisan webpush:vapid
```

Добавете двата ключа в стъпка 3 и пуснете отново `make-env.sh` и `up -d`. Генерирайте ги **само веднъж**: нова двойка ключове изключва всички абонирани телефони.

## Обновяване

```sh
git pull
docker compose -f deploy/docker-compose.yml build app nginx
docker compose -f deploy/docker-compose.yml up -d --wait
docker compose -f deploy/docker-compose.yml exec -T app php artisan migrate --force
```

Направете резервно копие **преди** обновяване.

## Резервни копия

Не може да се възстанови нищо друго освен базата (том `evhod_mysql`) и качените файлове (том `evhod_storage`). Redis пази само опашки и сесии.

```sh
sh deploy/backup.sh                                   # → /var/backups/evhod/db-<дата>.sql.gz и files-<дата>.tar.gz
BACKUP_DIR=/mnt/disk/evhod KEEP_DAYS=30 sh deploy/backup.sh
```

**Криптирайте ги:** копията съдържат личните данни на всички. Създайте ключ с [age](https://github.com/FiloSottile/age) на **своя** компютър: `age-keygen -o evhod-backup.key`. Пазете частния ключ извън сървъра, защото без него копията не се отварят. На сървъра подайте само публичния ключ (`age1…`) и пуснете копието всяка нощ с cron:

```cron
15 4 * * * BACKUP_AGE_RECIPIENT=age1… sh /път/до/e-vhod/deploy/backup.sh >> /var/log/evhod-backup.log 2>&1
```

**Копие на същия диск не пази от загуба на диска.** Синхронизирайте папката другаде, например с `rclone sync /var/backups/evhod remote:evhod-backups`. Пазете извън сървъра и `APP_KEY`, `DB_PASSWORD` и VAPID ключовете.

**Възстановяване** (на нов сървър първо стъпки 1–4 със същите тайни):

```sh
sh deploy/restore.sh /var/backups/evhod/db-<дата>.sql.gz /var/backups/evhod/files-<дата>.tar.gz
# криптирани: BACKUP_AGE_IDENTITY=/сигурно/място/evhod-backup.key sh deploy/restore.sh db-….sql.gz.age files-….tar.gz.age
```

Скриптът иска да напишете `restore`, спира приложението, зарежда базата и файловете и пуска миграциите. Изпробвайте възстановяването веднъж, преди да ви потрябва.

## Проверка и проблеми

```sh
docker compose -f deploy/docker-compose.yml ps                 # всички трябва да са "healthy"
docker compose -f deploy/docker-compose.yml logs -f app queue  # логове
```
Не пристигат имейли? Проверете `MAIL_*` и дали `queue` работи. Не се начисляват такси? Проверете дали `scheduler` работи.

## Лични данни

Ако пуснете своя инсталация за други хора, **вие сте администратор на личните данни** в нея: имена, обекти, задължения. Нужни са ви политика за поверителност (шаблонът е на `/app/privacy`, редактирайте го), защитен сървър и резервни копия. Правилата по ЗУЕС в системата не са проверени от юрист. Вижте предупреждението в [README](../README.md).
