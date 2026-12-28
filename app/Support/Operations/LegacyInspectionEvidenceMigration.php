<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\Inspection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Traslada referencias de fotos antiguas del disco public al disco privado.
 *
 * No borra los originales: su retirada requiere backup y verificación del operador.
 * El comando que utiliza este servicio funciona en modo simulación por defecto.
 */
final class LegacyInspectionEvidenceMigration
{
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif'];

    private const MAX_FILE_BYTES = 26214400;

    /**
     * @return array{scanned: int, pending: int, migrated: int, failed: int, errors: list<string>}
     */
    public function run(bool $apply, string $destinationDisk = 'local'): array
    {
        if (! in_array($destinationDisk, ['local', 's3'], true)) {
            throw new InvalidArgumentException('El disco de destino debe ser privado: local o s3.');
        }

        $stats = ['scanned' => 0, 'pending' => 0, 'migrated' => 0, 'failed' => 0, 'errors' => []];
        $source = Storage::disk('public');
        $destination = Storage::disk($destinationDisk);

        // El comando de mantenimiento procesa explícitamente todas las empresas.
        Inspection::withoutGlobalScopes()->orderBy('id')->chunkById(100, function ($inspections) use (
            $apply, $destinationDisk, $source, $destination, &$stats
        ): void {
            foreach ($inspections as $inspection) {
                $stats['scanned']++;
                $photos = $inspection->photos ?? [];

                if (! is_array($photos) || $photos === []) {
                    continue;
                }

                $legacy = [];
                $hasPrivatePhotos = false;
                $reason = null;

                foreach ($photos as $index => $path) {
                    if (! is_string($path) || $path === '') {
                        $reason = 'referencia de foto inválida';
                        break;
                    }

                    if (str_starts_with($path, 'rentadrive-evidence/')) {
                        $hasPrivatePhotos = true;

                        continue;
                    }

                    if (! $this->validLegacyPath($path)) {
                        $reason = 'ruta de origen insegura o extensión no admitida';
                        break;
                    }

                    try {
                        if (! $source->exists($path) || $source->size($path) > self::MAX_FILE_BYTES) {
                            $reason = 'origen ausente o tamaño superior a 25 MiB';
                            break;
                        }
                    } catch (Throwable) {
                        $reason = 'no se pudo comprobar el origen';
                        break;
                    }

                    $legacy[$index] = [
                        'source' => $path,
                        'target' => sprintf(
                            'rentadrive-evidence/%d/%d/legacy-%s.%s',
                            (int) $inspection->company_id,
                            (int) $inspection->getKey(),
                            hash('sha256', $path),
                            strtolower(pathinfo($path, PATHINFO_EXTENSION)),
                        ),
                    ];
                }

                if ($legacy === [] && $reason === null) {
                    continue;
                }

                if (! is_numeric($inspection->company_id) || (int) $inspection->company_id <= 0) {
                    $reason = 'empresa no identificada';
                }

                if ($hasPrivatePhotos && ($inspection->photo_disk ?: 'local') !== $destinationDisk) {
                    $reason = 'las fotos privadas existentes usan otro disco';
                }

                if ($reason !== null) {
                    $this->failure($stats, (int) $inspection->getKey(), $reason);

                    continue;
                }

                $stats['pending'] += count($legacy);

                if (! $apply) {
                    continue;
                }

                $created = [];

                try {
                    $updated = $photos;

                    foreach ($legacy as $index => $entry) {
                        $bytes = $source->get($entry['source']);

                        if (! is_string($bytes) || $bytes === '') {
                            throw new RuntimeException('La foto original no pudo leerse.');
                        }

                        if ($destination->exists($entry['target'])) {
                            if (hash('sha256', $destination->get($entry['target'])) !== hash('sha256', $bytes)) {
                                throw new RuntimeException('El destino existente tiene un contenido diferente.');
                            }
                        } else {
                            if (! $destination->put($entry['target'], $bytes)) {
                                throw new RuntimeException('No se pudo guardar la copia privada.');
                            }

                            $created[] = $entry['target'];

                            if (hash('sha256', $destination->get($entry['target'])) !== hash('sha256', $bytes)) {
                                throw new RuntimeException('La verificación de integridad falló.');
                            }
                        }

                        $updated[$index] = $entry['target'];
                    }

                    DB::transaction(static function () use ($inspection, $photos, $updated, $destinationDisk): void {
                        $current = Inspection::withoutGlobalScopes()->lockForUpdate()->findOrFail($inspection->getKey());

                        if ($current->photos !== $photos || (int) $current->company_id !== (int) $inspection->company_id) {
                            throw new RuntimeException('El expediente cambió durante la migración; vuelve a ejecutar el comando.');
                        }

                        $current->forceFill(['photos' => $updated, 'photo_disk' => $destinationDisk])->save();
                    });

                    $stats['migrated'] += count($legacy);
                } catch (Throwable $exception) {
                    foreach ($created as $path) {
                        $destination->delete($path);
                    }

                    $this->failure($stats, (int) $inspection->getKey(), $exception->getMessage());
                }
            }
        });

        return $stats;
    }

    private function validLegacyPath(string $path): bool
    {
        if (str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0")
            || str_contains($path, '://') || preg_match('~(^|/)\.\.?(/|$)~', $path) === 1) {
            return false;
        }

        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /**
     * @param  array{failed: int, errors: list<string>}  $stats
     */
    private function failure(array &$stats, int $inspectionId, string $reason): void
    {
        $stats['failed']++;

        if (count($stats['errors']) < 20) {
            // Nunca incluir rutas originales, imágenes ni datos personales.
            $stats['errors'][] = "Inspección #{$inspectionId}: {$reason}";
        }
    }
}
