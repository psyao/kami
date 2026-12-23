#!/usr/bin/env bash
# Runs in the cli container, in the empty site directory: creates a site from the starter kit with /kami,
# the checkout under test, as its Kami, then installs it as a deploy over SSH would.
set -euo pipefail

repository=()
if [ -n "${STARTER_REPOSITORY:-}" ]; then repository=(--repository="$STARTER_REPOSITORY"); fi
composer create-project psyao/kami-starter . "$STARTER_VERSION" "${repository[@]}" --no-install --no-scripts --no-interaction

# The checkout replaces the Kami the starter kit requires: dev-main on `next` and its branches, a release on `main`.
composer config repositories.kami '{"type":"path","url":"/kami","options":{"versions":{"psyao/kami":"dev-main"}}}'
composer require psyao/kami:dev-main --no-update
# Kami's own composer.json ignores it too, but only a root one counts: #747 removes both.
composer config --json policy.advisories.ignore-id '{"PKSA-fzw3-cjhk-3239": "psyao/kami#747"}'

cp .env.example .env
sed -i \
    -e 's|^APP_ENV=.*|APP_ENV=production|' \
    -e 's|^APP_DEBUG=.*|APP_DEBUG=false|' \
    -e 's|^DB_CONNECTION=.*|DB_CONNECTION=mariadb|' \
    -e 's|^# DB_HOST=.*|DB_HOST=mariadb|' \
    -e 's|^# DB_PORT=|DB_PORT=|' \
    -e 's|^# DB_DATABASE=.*|DB_DATABASE=kami|' \
    -e 's|^# DB_USERNAME=.*|DB_USERNAME=kami|' \
    -e 's|^# DB_PASSWORD=.*|DB_PASSWORD=kami|' \
    -e 's|^MAIL_MAILER=.*|MAIL_MAILER=log|' \
    .env
# The mail log, where the reset link is read: the starter kit's `next` defaults to SMTP, which the Submission step below sets up.
grep -q '^MAIL_MAILER=' .env || echo 'MAIL_MAILER=log' >> .env

# Dev requirements are resolved but never installed: the starter kit's Browser suite needs ext-sockets, which the host need not load.
composer install --no-dev --no-interaction --no-progress --ignore-platform-req=ext-sockets

# A composer.lock shipped by the starter kit wins over the path repository and installs a released Kami instead.
if [ "$(readlink -f vendor/psyao/kami)" != /kami ]; then
    echo "vendor/psyao/kami is not /kami: the smoke would test another Kami than the checkout (a composer.lock in the starter kit?)" >&2
    exit 1
fi
php artisan key:generate --no-interaction
# The planner's token, from the command a site owner runs, and Kami's tasks; the starter kit's `next` may already carry any of these lines.
token=$(php artisan kami:tick:url | sed -n 's/^KAMI_TICK_TOKEN=//p')
if grep -q '^KAMI_TICK_TOKEN=' .env; then sed -i "s|^KAMI_TICK_TOKEN=.*|KAMI_TICK_TOKEN=$token|" .env; else echo "KAMI_TICK_TOKEN=$token" >> .env; fi
# The queue the Tick works through, as the starter kit's `next` sets it.
if grep -q '^QUEUE_CONNECTION=' .env; then sed -i 's|^QUEUE_CONNECTION=.*|QUEUE_CONNECTION=database|' .env; else echo 'QUEUE_CONNECTION=database' >> .env; fi
grep -q 'Kami::schedule()' routes/console.php || echo '\Psyao\Kami\Facades\Kami::schedule();' >> routes/console.php
# A type with an Archive and a Feed (psyao/kami#623): the starter kit's News (psyao/kami#634) has an Archive and no Feed, so Smoke declares its own.
mkdir -p app/Content resources/views/kami
cat > app/Content/Post.php <<'PHP'
<?php

declare(strict_types=1);

namespace App\Content;

use Psyao\Kami\Content\ContentType;

final class Post extends ContentType
{
    protected ?string $prefix = 'articles';

    protected bool $archive = true;

    protected bool $feed = true;
}
PHP
for view in post post-archive; do
    cat > "resources/views/kami/$view.blade.php" <<'BLADE'
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head><x-kami::seo /></head>
<body>
@isset($entry)<h1>{{ $entry->title }}</h1>@endisset
@isset($entries)<ul>@foreach ($entries as $item)<li><a href="{{ $item->url() }}">{{ $item->title }}</a></li>@endforeach</ul>@endisset
</body>
</html>
BLADE
done
sed -i 's|^\(\s*\)Tag::class,|&\n\1App\\Content\\Post::class,|' config/kami.php
grep -q 'App\\Content\\Post::class' config/kami.php || { echo "config/kami.php lists no Tag::class to add the Post type after" >&2; exit 1; }
KAMI_ADMIN_PASSWORD=smoke-password php artisan kami:install --no-interaction --email=admin@example.test --name=Admin
php artisan optimize
