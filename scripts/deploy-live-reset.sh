#!/usr/bin/env bash

set -Eeuo pipefail

app_dir="${UJIANSMK_APP_DIR:-/var/www/ujiansmk}"
reset_release=ae112ca266ed58f9f32f89e38806c68f33c52368
reset_route=operations.activity.reset-locked

cd "$app_dir"

fail() {
    printf '%s\n' "$*" >&2
    exit 1
}

[[ $# -eq 1 && "$1" =~ ^[0-9a-f]{40}$ ]] || fail 'Berikan SHA lengkap rilis yang sudah diverifikasi.'
target="$1"
[[ -f .env && -f vendor/autoload.php ]] || fail 'Instalasi Laravel di direktori ini belum siap.'

exec {deploy_lock}>"$(git rev-parse --git-path ujiansmk-deploy.lock)"
flock -n "$deploy_lock" || fail 'Deployment lain sedang berjalan.'

git symbolic-ref --quiet HEAD >/dev/null || fail 'Checkout VPS harus berada pada branch rilis.'
for operation in rebase-merge rebase-apply MERGE_HEAD CHERRY_PICK_HEAD REVERT_HEAD sequencer; do
    [[ ! -e "$(git rev-parse --git-path "$operation")" ]] || fail 'Ada operasi Git yang masih berjalan.'
done
[[ -z "$(git status --porcelain --untracked-files=no)" ]] || fail 'Ada perubahan file lokal. Periksa git status.'

git fetch origin "$target"
current="$(git rev-parse HEAD)"
printf 'Versi VPS: %s\n' "$current"
git merge-base --is-ancestor "$reset_release" "$target" ||
    fail 'Rilis tidak memuat reset massal. Checkout belum diubah.'

candidate="$target"
needs_merge=false
if git merge-base --is-ancestor "$target" "$current"; then
    candidate="$current"
elif ! git merge-base --is-ancestor "$current" "$target"; then
    if ! merge_result="$(git merge-tree --write-tree "$current" "$target" 2>&1)"; then
        printf '%s\n' "$merge_result" >&2
        fail 'Penggabungan rilis dengan commit lokal tidak berhasil. Checkout belum diubah.'
    fi
    candidate="${merge_result%%$'\n'*}"
    git cat-file -e "$candidate^{tree}"
    needs_merge=true
fi

stage="$(mktemp -d)"
cache_stage=''
trap 'rm -rf -- "$stage"; if [[ -n "$cache_stage" ]]; then rm -rf -- "$cache_stage"; fi' EXIT

git diff --name-only --no-renames "$current" "$candidate" > "$stage/files"
while IFS= read -r file; do
    case "$file" in
        app/Http/Controllers/ExamOperationsController.php|app/Services/Exams/ExamSecurityService.php|app/Support/TablePagination.php|routes/web.php)
            git show "$candidate:$file" | php -l
            ;;
        public/js/participant-polling.js|resources/views/operations/activity-table.blade.php|resources/views/operations/index.blade.php|resources/views/pagination/data.blade.php|scripts/deploy-live-reset.sh|tests/Browser/participant-polling.test.mjs|tests/Feature/GroupedSchedulingTest.php|tests/Feature/StudentExamFlowTest.php)
            ;;
        *)
            fail "Perubahan di luar paket pemantauan: $file. Checkout belum diubah."
            ;;
    esac
done < "$stage/files"

cache_path="$(php -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    echo $app->getCachedRoutesPath();
')"
[[ "$cache_path" = /* ]] || fail 'Lokasi cache rute tidak valid.'
if [[ -e "$cache_path" ]]; then
    [[ -f "$cache_path" && ! -L "$cache_path" ]] || fail 'Cache rute bukan file biasa.'
    cache_stage="$(mktemp -d "$(dirname "$cache_path")/.live-routes.XXXXXXXX")"
fi

verify_route() {
    php artisan route:list --name="$reset_route" --json | php -r '
        $routes = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        foreach ($routes as $route) {
            if ($route["name"] === $argv[1] && $route["method"] === "POST") {
                exit(0);
            }
        }
        fwrite(STDERR, "Rute reset massal belum tersedia.\n");
        exit(1);
    ' "$reset_route"
}

[[ "$(git rev-parse HEAD)" = "$current" && -z "$(git status --porcelain --untracked-files=no)" ]] ||
    fail 'Checkout berubah selama persiapan. Jalankan ulang perintah.'
if $needs_merge; then
    candidate="$(git commit-tree "$candidate" -p "$current" -p "$target" -m 'Gabungkan rilis reset massal untuk CBT aktif')"
fi
git merge --ff-only --no-overwrite-ignore "$candidate"

if [[ -n "$cache_stage" ]]; then
    next_cache="$cache_stage/routes.php"
    APP_ROUTES_CACHE="$next_cache" php artisan route:cache
    APP_ROUTES_CACHE="$next_cache" verify_route
    chmod --reference="$cache_path" "$next_cache"
    chgrp --reference="$cache_path" "$next_cache"
    mv -f -- "$next_cache" "$cache_path"
fi

verify_route
git log -1 --oneline
printf '%s\n' 'Rute reset massal siap. Laravel tetap online selama pemasangan.'
