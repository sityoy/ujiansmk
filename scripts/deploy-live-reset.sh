#!/usr/bin/env bash

set -Eeuo pipefail

app_dir="$(cd "${UJIANSMK_APP_DIR:-/var/www/ujiansmk}" && pwd -P)"
reset_release=ae112ca266ed58f9f32f89e38806c68f33c52368
monitoring_release=4fe3af686c5e488bd1a76ea633bd87ae2086b41c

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
        app/Http/Controllers/ExamOperationsController.php|app/Http/Controllers/ParticipantMonitorLinkController.php|\
        app/Http/Middleware/SetBrowserSecurityHeaders.php|app/Services/Exams/ExamAttemptResetService.php|\
        app/Services/Exams/ExamSecurityService.php|app/Support/TablePagination.php|routes/web.php)
            git show "$candidate:$file" | php -l
            ;;
        public/js/participant-polling.js|public/build/manifest.json|public/build/assets/app-*.css|\
        resources/views/operations/activity-history.blade.php|resources/views/operations/activity-table.blade.php|\
        resources/views/operations/class-recap.blade.php|resources/views/operations/index.blade.php|\
        resources/views/operations/recap-report.blade.php|resources/views/operations/reset-violations-form.blade.php|\
        resources/views/operations/shared-monitor.blade.php|resources/views/operations/show.blade.php|resources/views/operations/session-navigator.blade.php|\
        resources/views/components/exam-incident-entry.blade.php|resources/views/pagination/data.blade.php|\
        resources/views/questions/index.blade.php|resources/views/questions/print.blade.php|\
        resources/views/trial-question-banks/questions.blade.php|scripts/deploy-live-reset.sh|\
        tests/Browser/participant-polling.test.mjs|tests/Feature/GroupedSchedulingTest.php|\
        tests/Feature/QuestionBankAccessTest.php|tests/Feature/StudentExamFlowTest.php)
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

# Build and check the release outside the live checkout using the installed packages.
staged_app="$stage/release"
mkdir -p "$staged_app/vendor" "$stage/views"
git archive "$candidate" | tar -x -C "$staged_app"
ln -s "$app_dir/.env" "$staged_app/.env"
for package in "$app_dir"/vendor/*; do
    case "${package##*/}" in
        autoload.php|composer) cp -a -- "$package" "$staged_app/vendor/" ;;
        *) ln -s "$package" "$staged_app/vendor/" ;;
    esac
done

candidate_cache="$stage/candidate-routes.php"
php artisan route:list --json > "$stage/current-routes.json"
(
    cd "$staged_app"
    export APP_ROUTES_CACHE="$candidate_cache" APP_CONFIG_CACHE="$stage/config.php"
    export APP_PACKAGES_CACHE="$stage/packages.php" APP_SERVICES_CACHE="$stage/services.php"
    export APP_EVENTS_CACHE="$stage/events.php" VIEW_COMPILED_PATH="$stage/views"
    php artisan route:cache
    php artisan view:cache
    find "$stage/views" -type f -name "*.php" -print0 | xargs -0 -r -n 1 php -l >/dev/null
    php artisan route:list --json > "$stage/candidate-routes.json"
)

verify_routes() {
    php -r '
        function routes(string $path): array {
            $routes = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            return array_column($routes, null, "name");
        }
        $current = routes($argv[1]);
        $candidate = routes($argv[2]);
        $required = [
            "operations.activity.reset-locked" => "POST",
            "student.exams.answer" => "PUT",
            "student.exams.submit" => "POST",
            "tryout.answer" => "PUT",
            "tryout.submit" => "POST",
        ];
        if ($argv[3] === "latest") {
            $required += [
                "operations.activity.history" => "GET|HEAD",
                "operations.activity.recap" => "GET|HEAD",
                "operations.sessions.recap" => "GET|HEAD",
                "operations.attempts.reset-violations" => "POST",
                "operations.assignments.reset-attempt" => "POST",
                "participant-monitor.show" => "GET|HEAD",
            ];
        }
        foreach ($required as $name => $method) {
            if (($candidate[$name]["method"] ?? null) !== $method) {
                fwrite(STDERR, "Rute pemantauan belum lengkap: $name.\n");
                exit(1);
            }
        }
        foreach ($current as $name => $route) {
            if (is_string($name) && (str_starts_with($name, "student.") || str_starts_with($name, "tryout."))
                && ($candidate[$name] ?? null) !== $route) {
                fwrite(STDERR, "Rute peserta berubah: $name.\n");
                exit(1);
            }
        }
    ' "$stage/current-routes.json" "$1" "$release_kind"
}

release_kind=original
if git merge-base --is-ancestor "$monitoring_release" "$target"; then
    release_kind=latest
fi
verify_routes "$stage/candidate-routes.json" || fail 'Pemeriksaan rute gagal. Checkout belum diubah.'
if [[ -n "$cache_stage" ]]; then
    cp -- "$candidate_cache" "$cache_stage/routes.php"
    chmod --reference="$cache_path" "$cache_stage/routes.php"
    chgrp --reference="$cache_path" "$cache_stage/routes.php"
fi

[[ "$(git rev-parse HEAD)" = "$current" && -z "$(git status --porcelain --untracked-files=no)" ]] ||
    fail 'Checkout berubah selama persiapan. Jalankan ulang perintah.'
if $needs_merge; then
    candidate="$(git commit-tree "$candidate" -p "$current" -p "$target" -m 'Gabungkan rilis pemantauan untuk CBT aktif')"
fi
git merge --ff-only --no-overwrite-ignore "$candidate"

if [[ -n "$cache_stage" ]]; then
    mv -f -- "$cache_stage/routes.php" "$cache_path"
fi

php artisan route:list --json > "$stage/deployed-routes.json"
verify_routes "$stage/deployed-routes.json"
git merge-base --is-ancestor "$target" HEAD
git log -1 --oneline
printf '%s\n' 'Rilis pemantauan terpasang. Laravel tetap online selama pemasangan.'
