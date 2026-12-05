<?php

declare(strict_types=1);

namespace App\Domain\Reports\Actions;

use App\Domain\Reports\Data\DateRange;
use App\Support\ValueObjects\DecimalScale;
use BcMath\Number;

/**
 * DEC-04 / DEC-07: exportación de reportes a CSV sin dependencias nuevas.
 * BOM UTF-8 para que Excel en Windows abra tildes y ñ, punto y coma como
 * separador y coma decimal (Excel en español no interpreta el punto decimal),
 * sin separador de miles para que las celdas sigan siendo números.
 */
class ExportReportToCsvAction
{
    private const UTF8_BOM = "\xEF\xBB\xBF";

    public const DELIMITER = ';';

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    public function execute(array $headers, array $rows): string
    {
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            return self::UTF8_BOM.implode(self::DELIMITER, $headers)."\n";
        }

        fwrite($stream, self::UTF8_BOM);
        fputcsv($stream, $headers, self::DELIMITER, '"', '\\');

        foreach ($rows as $row) {
            fputcsv($stream, $row, self::DELIMITER, '"', '\\');
        }

        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);

        return is_string($content) ? $content : self::UTF8_BOM.implode(self::DELIMITER, $headers)."\n";
    }

    /**
     * Celda numérica del CSV: decimal exacto con coma, sin separador de miles.
     * Un valor ausente queda como celda vacía (nunca se inventa un cero).
     */
    public static function decimal(string|Number|null $value, int $scale = 2): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '';
        }

        return str_replace('.', ',', (string) DecimalScale::round($value, $scale));
    }

    public static function filename(string $prefix, DateRange $range): string
    {
        return "{$prefix}-{$range->fromLocalDate()}-{$range->toLocalDate()}.csv";
    }
}
