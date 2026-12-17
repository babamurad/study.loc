#!/bin/bash

# Запускает тесты (php artisan test / Pest) с отключённым OPcache для CLI.
#
# Зачем: на этом OSPanel-окружении PHP CLI хранит скомпилированный байт-код
# в OPcache между запусками и иногда не замечает, что файл теста уже
# поправлен на диске — тест падает на давно исправленной ошибке
# ("Class ... not found" и т.п.), хотя сам код уже в порядке.
# Отключение opcache.enable_cli для одного запуска убирает этот ложный
# результат, не трогая настройки OPcache для сайта (php.ini не меняется).
#
# Использование:
#   ./test.sh                        # весь набор тестов
#   ./test.sh --filter=QuizFlowTest  # как обычно, любые опции artisan test

set -e

cd "$(dirname "${BASH_SOURCE[0]}")"

if [ -n "$PHP_BIN" ]; then
    PHP="$PHP_BIN"
elif command -v php >/dev/null 2>&1; then
    PHP="php"
else
    # Локально на этой машине (OSPanel на Windows) php.exe не всегда есть в PATH.
    # Берём версию, которую требует composer.json (PHP 8.3), если её не
    # подходит — задайте свою через переменную окружения PHP_BIN.
    CANDIDATE="/c/OSPanel/modules/PHP-8.3/php.exe"
    if [ -x "$CANDIDATE" ]; then
        PHP="$CANDIDATE"
    else
        echo "Не найден php. Укажите путь через PHP_BIN=/путь/к/php.exe ./test.sh" >&2
        exit 1
    fi
fi

"$PHP" -d opcache.enable_cli=0 artisan test "$@"
