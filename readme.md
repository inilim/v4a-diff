<div align="center">

# V4A Diff

**Аппликатор контекстных diff-патчей для PHP**

Применяйте читаемые патчи к строкам и файлам, получайте структурированный diff и безопасно выполняйте операции create, update, delete и move.

[![PHP >= 8.4](https://img.shields.io/badge/PHP-%3E%3D8.4-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](https://opensource.org/licenses/MIT)

</div>

---

## Содержание

- [Возможности](#возможности)
- [Требования](#требования)
- [Установка](#установка)
- [Быстрый старт](#быстрый-старт)
- [Формат V4A](#формат-v4a)
- [Режимы](#режимы)
- [Публичный API](#публичный-api)
- [Генерация diff](#генерация-diff)
- [Работа с файлами](#работа-с-файлами)
- [Результаты](#результаты)
- [Уточнение diff](#уточнение-diff)
- [Нечёткое сопоставление](#нечёткое-сопоставление)
- [Ошибки и безопасность](#ошибки-и-безопасность)
- [Ограничения](#ограничения)
- [Разработка](#разработка)
- [Лицензия](#лицензия)

---

## Возможности

- **Контекстное применение.** Строки исходника сопоставляются по контексту, а не только по номеру строки.
- **Понятный формат.** Префиксы `+`, `-`, ` ` и якоря `@@` визуально читаются человеком.
- **Create, update, delete, move.** Строковый API и файловый API с атомарной записью.
- **Генерация diff.** Строит V4A-патч по двум строкам или файлам.
- **Нечёткое сопоставление.** Аккуратно переживает различия в пробелах, Unicode-кавычках, тире и неразрывных пробелах.
- **Структурированный результат.** Получайте итоговый текст и список строк с номерами `oldLine` и `newLine`.
- **Refiner.** Разбивайте замены на внутристрочные сегменты для подсветки изменений.
- **PHP 8.4+.** Современный строгий код, readonly value objects и enum `ApplyMode`.

---

## Требования

- PHP 8.4 или выше.
- Composer.
- Для расширенной Unicode-нормализации желательно расширение `intl` с классом `Normalizer`. Без него библиотека продолжает работать.
- Для файловых операций исходный файл должен существовать, а каталог назначения должен быть доступен для записи. Недостающие каталоги назначения создаются автоматически.

---

## Установка

~~~bash
composer require inilim/v4a-diff
~~~

---

## Быстрый старт

~~~php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Inilim\V4A\ApplyMode;
use Inilim\V4A\V4A;

$source = "Hello, world!\n";

$diff = <<<'DIFF'
@@ Hello, world!
-Hello, world!
+Hello, V4A!
DIFF;

$result = V4A::apply($source, $diff, ApplyMode::UPDATE);

echo $result->text;
// Hello, V4A!
~~~

`$result->text` содержит итоговый текст, а `$result->diff` — подробный список строк изменений.

---

## Формат V4A

Патч состоит из одной или нескольких секций:

~~~text
@@ <якорь>
<префикс><содержимое>
~~~

Поддерживаются следующие префиксы:

| Префикс | Значение | Участвует в поиске контекста |
|---|---|---|
| ` ` | Контекстная строка | Да |
| `-` | Удаляемая строка | Да, как ожидаемое содержимое исходника |
| `+` | Добавляемая строка | Нет |
| Пустая строка | Пустая контекстная строка | Да |

### Якоря и секции

~~~diff
@@ class Greeter
-class Greeter
+final class Greeter
~~~

- `@@ <якорь>` находит опорную строку и применяет контекст начиная с найденной позиции.
- `@@` без текста можно использовать как разделитель секций.
- Первая секция может начинаться сразу с контекста, без якоря.
- Для последующих секций используйте якорь или `@@`.
- `*** End of File` после секции указывает, что контекст нужно искать ближе к концу файла.
- Удаляемые строки входят в проверяемый контекст. Их содержимое должно совпасть с исходником с учётом допустимого fuzzy-сопоставления.

### Envelope-строки

Обёртки и заголовки совместимости распознаются и отбрасываются при разборе:

~~~diff
*** Begin Patch
*** Update File: src/Greeter.php
@@ class Greeter
-class Greeter
+final class Greeter
*** End Patch
~~~

Поддерживаются строки:

- `*** Begin Patch`
- `*** End Patch`
- `*** Add File: <path>`
- `*** Delete File: <path>`
- `*** Update File: <path>`
- `*** Move to: <path>`
- `--- a/<path>`
- `+++ b/<path>`
- `\ No newline at end of file`

> [!IMPORTANT]
> Заголовки `*** Add File`, `*** Delete File` и `*** Update File` не выполняют автоматическую маршрутизацию по нескольким файлам. Один вызов применяет патч к одному источнику. Для multi-file patch пройдите по файлам самостоятельно и вызовите `V4A::applyFile()` для каждого файла.

---

## Режимы

| Режим | Строковое значение | Строковый API | Файловый API |
|---|---|---|---|
| `ApplyMode::UPDATE` | `update` | Применяет патч и возвращает обновлённый текст. | Требует существующий файл; записывает только при изменениях. |
| `ApplyMode::CREATE` | `create` | Разбирает патч из строк с префиксом `+` и создаёт текст с нуля. | Ошибка, если файл уже существует; создаёт новый файл. |
| `ApplyMode::DELETE` | `delete` | Возвращает пустой текст и diff из удалённых строк. | Удаляет существующий файл. |
| `ApplyMode::MOVE` | `move` | Обрабатывается как `UPDATE` на строковом уровне. | Перемещает файл, при необходимости применяя изменения. |

### UPDATE

~~~php
$result = V4A::apply($source, $diff, ApplyMode::UPDATE);
~~~

### CREATE

~~~php
$result = V4A::applyFile(
    __DIR__ . '/generated/Greeter.php',
    <<<'DIFF'
+<?php
+
+declare(strict_types=1);
+
+final class Greeter
+{
+}
DIFF,
    ApplyMode::CREATE
);
~~~

> [!NOTE]
> Все содержательные строки create-патча должны начинаться с `+`. Недостающие каталоги назначения создаются автоматически.

### DELETE

~~~php
$result = V4A::applyFile(
    __DIR__ . '/generated/Greeter.php',
    '',
    ApplyMode::DELETE
);

$result->deleted; // true
~~~

В режиме `DELETE` содержимое diff не используется: удаляется весь исходный файл.

### MOVE

Чистое перемещение через параметр `targetPath`:

~~~php
$result = V4A::applyFile(
    __DIR__ . '/src/Legacy.php',
    '',
    ApplyMode::MOVE,
    __DIR__ . '/src/Modern.php'
);
~~~

Перемещение с изменениями и указанием цели через `*** Move to:`:

~~~php
$result = V4A::applyFile(
    __DIR__ . '/src/Legacy.php',
    <<<'DIFF'
*** Move to: src/Modern.php
@@ final class Legacy
-final class Legacy
+final class Modern
DIFF,
    ApplyMode::MOVE
);
~~~

Если передан `targetPath`, он имеет приоритет над `*** Move to:`. Если цель не указана ни там, ни там, выбрасывается `RuntimeException`.

---

## Публичный API

### `V4A::apply()`

~~~php
public static function apply(
    ?string $sourceText,
    ?string $diffText,
    ApplyMode|string $mode = ApplyMode::UPDATE
): ApplyDiffResult
~~~

Применяет патч к строке. Значения `null` трактуются как пустые строки. Режим можно передать enum-значением или строкой: `update`, `create`, `delete`, `move`.

### `V4A::applyString()`

Алиас `V4A::apply()`.

### `V4A::applyFile()`

~~~php
public static function applyFile(
    string $path,
    string $diffText,
    ApplyMode|string $mode = ApplyMode::UPDATE,
    ?string $targetPath = null
): FileApplyResult
~~~

Применяет патч к файлу. Для `CREATE` параметр `$path` — создаваемый файл. Для `MOVE` `$targetPath` задаёт новое расположение.

### `V4A::applyToFile()`

Алиас `V4A::applyFile()`.

### `V4A::refine()`

~~~php
public static function refine(mixed $diffLines): array
~~~

Принимает массив `DiffLine` и возвращает новый массив `DiffLine` с заполненными сегментами `segments` для парных замен. Если передан не массив, возвращается пустой массив.

### `V4A::generate()`

~~~php
public static function generate(
    ?string $sourceText,
    ?string $targetText,
    int $contextLines = 3
): string
~~~

Строит V4A-патч, который преобразует `$sourceText` в `$targetText`. Значения `null` трактуются как пустые строки. Если тексты совпадают, возвращается пустая строка.

### `V4A::generateString()`

Алиас `V4A::generate()`.

### `V4A::generateFile()`

~~~php
public static function generateFile(
    string $sourcePath,
    string $targetPath,
    ?string $filePath = null,
    int $contextLines = 3
): string
~~~

Читает два файла и возвращает V4A-патч с заголовком `*** Update File:`. Если `$filePath` не указан, в заголовке используется `$sourcePath`. Если содержимое файлов совпадает, возвращается пустая строка.

### Константы типов строк

~~~php
use Inilim\V4A\DiffLineType;

DiffLineType::ADD;
DiffLineType::DELETE;
DiffLineType::EQUAL;
~~~

---

## Генерация diff

`V4A::generate()` строит V4A-патч по двум текстам. Патч можно передать в `V4A::apply()`.

~~~php
$source = "Hello, world!\n";
$target = "Hello, V4A!\n";

$patch = V4A::generate($source, $target);

echo $patch;
~~~

Для файлов используйте `V4A::generateFile()`:

~~~php
$patch = V4A::generateFile(
    __DIR__ . '/old/Example.php',
    __DIR__ . '/new/Example.php',
    'src/Example.php'
);
~~~

Третий параметр задаёт путь в заголовке `*** Update File:`. Если он не указан, используется исходный путь. Если тексты совпадают, возвращается пустая строка. Параметр `$contextLines` управляет количеством контекстных строк вокруг изменений и по умолчанию равен `3`.

---

## Работа с файлами

`V4A::applyFile()` — безопасный адаптер для файловой системы.

- Для `UPDATE`, `DELETE` и `MOVE` исходный файл должен существовать.
- Для `CREATE` файл не должен существовать.
- Для `MOVE` целевой файл не должен существовать, если цель отличается от источника.
- Если `MOVE` выполняется в тот же путь, изменение обрабатывается как обычный `UPDATE`.
- Запись выполняется атомарно: временный файл создаётся в том же каталоге, затем выполняется `rename`.
- При возможности используется `fsync`.
- Режим прав существующего файла сохраняется для `UPDATE` и `MOVE`.
- При создании нового файла права вычисляются через `0666 & ~umask()`.
- При ошибке удаления исходника после перемещения библиотека пытается удалить уже созданную целевую копию.
- Недостающие каталоги назначения создаются автоматически при записи.

Флаги результата:

- `written` — `true`, если файл был записан или перезаписан.
- `written` — `false` для `UPDATE` без изменений и для `MOVE` в тот же путь без изменений.
- `deleted` — `true` только для `ApplyMode::DELETE`.
- При `MOVE` исходный файл удаляется, но `deleted` остаётся `false`: на перемещение указывает `targetPath`.

---

## Результаты

### `ApplyDiffResult`

~~~php
use Inilim\V4A\Types\ApplyDiffResult;

$result = V4A::apply($source, $diff);

$result->text;   // итоговый текст
$result->diff;   // list<DiffLine>
$result->source; // исходный текст
~~~

Метод `toArray()` возвращает массив:

~~~php
$array = $result->toArray();
~~~

Пример структуры:

~~~php
[
    'text' => "Hello, V4A!\n",
    'diff' => [
        [
            'type' => 'delete',
            'value' => 'Hello, world!',
            'oldLine' => 1,
            'newLine' => null,
        ],
        [
            'type' => 'add',
            'value' => 'Hello, V4A!',
            'oldLine' => null,
            'newLine' => 1,
        ],
        [
            'type' => 'equal',
            'value' => '',
            'oldLine' => 2,
            'newLine' => 2,
        ],
    ],
    'source' => "Hello, world!\n",
]
~~~

### `DiffLine`

~~~php
use Inilim\V4A\Types\DiffLine;

$line->type;     // add, delete или equal
$line->value;    // содержимое строки
$line->oldLine;  // номер строки в источнике или null
$line->newLine;  // номер строки в результате или null
$line->segments; // null или list<CharSegment>
~~~

### `CharSegment`

~~~php
use Inilim\V4A\Types\CharSegment;

$segment->type;  // add, delete или equal
$segment->value; // фрагмент строки
~~~

### `FileApplyResult`

~~~php
use Inilim\V4A\Types\FileApplyResult;

$result->result;     // ApplyDiffResult
$result->sourcePath; // исходный путь
$result->targetPath; // целевой путь или null
$result->written;    // bool
$result->deleted;    // bool
~~~

---

## Уточнение diff

Refiner разбивает последовательные блоки удалений и добавлений на внутристрочные сегменты. Это удобно для подсветки изменений в UI.

~~~php
use Inilim\V4A\V4A;

$result = V4A::apply($source, $diff);
$refined = V4A::refine($result->diff);

foreach ($refined as $line) {
    if (null === $line->segments) {
        continue;
    }

    foreach ($line->segments as $segment) {
        echo $segment->type . ': ' . $segment->value . PHP_EOL;
    }
}
~~~

`refine()` не меняет итоговый текст. Он только дополняет `DiffLine` метаданными `segments`.

---

## Нечёткое сопоставление

Перед нечётким сопоставлением всегда проверяется точное совпадение.

Для якорей используются стратегии:

1. Точное совпадение.
2. Обрезка пробелов по краям.
3. Unicode-нормализация и замена типографических символов.

Для контекста используются стратегии:

1. Точное совпадение.
2. Игнорирование пробелов в конце строки.
3. Схлопывание повторяющихся пробелов.
4. Обрезка пробелов по краям.
5. Unicode-нормализация и замена типографических символов.

Unicode-нормализация помогает сопоставить:

- разные виды дефисов и тире;
- типографические кавычки;
- многоточия;
- неразрывные и узкие пробелы.

> [!TIP]
> Если в файле есть повторяющиеся строки, добавляйте больше окружающего контекста и делайте якорь уникальным. Неоднозначный точный якорь может привести к `DiffSyntaxException`.

Маркер `*** End of File` заставляет библиотеку сначала искать контекст ближе к концу файла, а затем использовать обычный поиск.

---

## Ошибки и безопасность

| Исключение | Когда возникает |
|---|---|
| `DiffSyntaxException` | Неверный синтаксис патча, пустая секция, неизвестный маркер, несопоставленный контекст, неоднозначный точный якорь. |
| `RuntimeException` | Файл не существует, файл уже существует, нет доступа к каталогу, не удалось создать временный файл, не удалось переместить или удалить файл. |
| `RangeException` | Чанк выходит за границы источника или пересекается с уже применённым чанком. |
| `ValueError` | В `ApplyMode::from()` передана неизвестная строковая константа режима. |

`DiffSyntaxException` наследуется от `InvalidArgumentException`:

~~~php
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\V4A;

try {
    V4A::apply($source, $diff);
} catch (DiffSyntaxException $exception) {
    echo $exception->getMessage();
}
~~~

Файловые ошибки обычно представлены `RuntimeException`:

~~~php
use Inilim\V4A\ApplyMode;
use Inilim\V4A\V4A;

try {
    V4A::applyFile(__DIR__ . '/src/Example.php', $diff, ApplyMode::UPDATE);
} catch (RuntimeException $exception) {
    echo $exception->getMessage();
}
~~~

### Безопасность файловых операций

- Изменения записываются через временный файл в том же каталоге.
- Сначала выполняется запись и сброс буферов, затем замена через `rename`.
- Для `MOVE` реализована попытка откатить целевую копию при ошибке удаления источника.
- Библиотека создаёт недостающие каталоги назначения при записи, но не пытается угадать структуру проекта.
- Встроенной блокировки файлов нет. При конкурентных изменениях используйте внешнюю синхронизацию.

---

## Ограничения

- Один вызов — один источник/document. Multi-file patch не разбивается автоматически.
- `*** Update File`, `*** Add File` и `*** Delete File` являются совместимыми заголовками, но не выбирают файл за вас.
- В режиме `DELETE` содержимое diff игнорируется.
- Служебная строка `\ No newline at end of file` принимается для совместимости и игнорируется.
- Недостающие каталоги назначения создаются автоматически при записи.
- Встроенной файловой блокировки нет.
- Fuzzy-сопоставление не заменяет бизнес-валидацию результата. Для повторяющихся участков используйте достаточный контекст.

---

## Лицензия

Проект распространяется под лицензией [MIT](https://opensource.org/licenses/MIT).