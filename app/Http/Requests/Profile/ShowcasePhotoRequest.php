<?php

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Foto da capa ou da galeria. `dimensions` protege a memória: um PNG de poucos KB pode abrir
 * em centenas de megapixels. O app já envia reduzido, então o limite não aparece no uso normal.
 */
class ShowcasePhotoRequest extends FormRequest
{
    public const MAX_CAPTION = 120;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'photo' => [
                'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120',
                'dimensions:min_width=400,min_height=300,max_width=6000,max_height=6000',
            ],
            'caption' => ['nullable', 'string', 'max:'.self::MAX_CAPTION],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'photo.required' => 'Selecione uma imagem.',
            'photo.image' => 'O arquivo enviado deve ser uma imagem.',
            'photo.mimes' => 'A foto deve estar em jpg, jpeg, png ou webp.',
            'photo.max' => 'A foto deve ter no máximo 5MB.',
            'photo.dimensions' => 'A foto deve ter pelo menos 400 x 300 pixels.',
        ];
    }
}
