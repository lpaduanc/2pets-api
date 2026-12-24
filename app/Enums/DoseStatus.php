<?php

namespace App\Enums;

/** Situação de uma dose. `PENDING` nunca é gravado: é a ausência de registro. */
enum DoseStatus: string
{
    case PENDING = 'pending';
    case GIVEN = 'given';
    case SKIPPED = 'skipped';
}
