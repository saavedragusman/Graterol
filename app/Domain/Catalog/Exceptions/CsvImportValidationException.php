<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Exceptions;

use RuntimeException;

/**
 * Error de validación en la importación masiva de productos desde CSV.
 * Agrupa todos los errores detectados antes de escribir para garantizar
 * la política todo-o-nada.
 */
class CsvImportValidationException extends RuntimeException
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(
        public readonly array $errors,
    ) {
        parent::__construct(implode("\n", $errors));
    }
}
