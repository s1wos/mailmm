<?php

namespace App\Http\Requests;

use Illuminate\Support\Facades\Validator;

final class ChangeGuestMailboxRequest
{
    public static function rules(bool $forPanel = false): array
    {
        return [
            'domain' => $forPanel
                ? ['sometimes', 'required', 'string', 'max:252']
                : ['sometimes', 'required', 'string', 'integer', 'min:1'],
            'format' => ['sometimes', 'required', 'string', 'in:random,words'],
        ];
    }

    public static function validate(array $input): array
    {
        return Validator::validate($input, self::rules(), [
            'domain.*' => 'Выберите доступный почтовый домен.',
        ]);
    }
}
