<?php

namespace App\Services\Profile;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Spatie\Image\Enums\ImageDriver;
use Spatie\Image\Image;

/**
 * Regrava a foto como JPEG de até 1600 px.
 *
 * Não é só peso: foto de celular carrega a localização GPS nos metadados, e esta vai para uma
 * página pública — a do vet volante apontaria para a casa dele ou do cliente. Regravar pelo GD
 * descarta os metadados (a rotação é aplicada antes). É síncrono porque não há worker de fila.
 */
final class ShowcaseImageNormalizer
{
    private const MAX_WIDTH = 1600;

    private const QUALITY = 82;

    public function toJpeg(UploadedFile $photo): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.Str::uuid()->toString().'.jpg';

        $image = Image::useImageDriver(ImageDriver::Gd)->loadFile($photo->getRealPath());

        if ($image->getWidth() > self::MAX_WIDTH) {
            $image->width(self::MAX_WIDTH);
        }

        $image->quality(self::QUALITY)->save($path);

        return $path;
    }
}
