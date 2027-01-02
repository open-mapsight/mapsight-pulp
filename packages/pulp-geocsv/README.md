# Pulp GeoCSV

Extension for the Pulp library to handle CSV files with geographic data.

## Features

- **Coordinate Re-projection:** Reproject `x,y`, `xy`, and `wkt` coordinate columns in memory (`fromCsv()` / `reproject()` / `toCsv()`) or in constant memory (`reprojectStream()`).
- **Customizable Mapping:** Configure coordinate columns, decimal separators, coordinate separators, and CSV delimiters.
- **Header Support:** Handles CSV headers, UTF-8 BOMs, and ISO-8859-1 fallback.
- **Stream Integration:** Works seamlessly with other Pulp handlers such as `PulpGeoJSON::fromCsvStream()` and atomic `Pulp::dest()`.

## Constant-Memory Streaming

For large CSV files, use `PulpGeoCSV::reprojectStream()` directly on raw files without `fromCsv()` or `toCsv()`. Rows are streamed one by one and written to an ephemeral path-backed `File`:

```php
use OpenMapsight\Pulp;
use OpenMapsight\PulpGeoCSV;
use OpenMapsight\pulpgeocsv\Domain\ProjectionInfo;

$input = ProjectionInfo::build(
    ProjectionInfo::TYPE_X_Y,
    'x',
    'y',
    null,
    null,
    'EPSG:4326',
    ',',
    ','
);
$output = ProjectionInfo::build(
    ProjectionInfo::TYPE_X_Y,
    'out_x',
    'out_y',
    null,
    null,
    'EPSG:3857',
    '.',
    ','
);

Pulp::start()
    ->pipe(Pulp::src('.*\.csv', __DIR__ . '/input'))
    ->pipe(PulpGeoCSV::reprojectStream($input, $output))
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

Supported `$options`:

- `fieldSeparator` (default `';'`), `lineSeparator` (default `"\n"`), `quoteChar` (default `'"'`)
- `outputFieldSeparator`, `outputLineSeparator`, `outputQuoteChar` (default to the input dialect)
- `alwaysIncludeErrorsColumn` (default `false`): emit the `errors` column unconditionally for guaranteed single-pass streaming even when errors occur late in the file.

Rows are read like `fromCsv()` (backslash escapes are removed), but a quoted field may contain the line separator, and a UTF-8 BOM is dropped. On output, fields that contain the output line separator are quoted as well.
