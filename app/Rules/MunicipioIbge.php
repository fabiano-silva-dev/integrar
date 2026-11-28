<?php

namespace App\Rules;

use App\Services\Nfse\MunicipiosIbge;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class MunicipioIbge implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || app(MunicipiosIbge::class)->rotulo($value) === null) {
            $fail('Selecione o município da prestação.');
        }
    }
}
