<?php

namespace App\Http\Requests\Api\Application\Servers;

class UpdateServerFreeTrialRequest extends ServerWriteRequest
{
    /**
     * @return array<array-key, mixed>
     */
    public function rules(): array
    {
        return [
            /** True while the server runs only on free sats (it takes no uploads), false once something has been paid into it. */
            'free_trial' => ['required', 'boolean'],
        ];
    }
}
