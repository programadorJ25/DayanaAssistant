<?php

namespace Tests\Support;

use App\Exceptions\DriveApiException;
use App\Exceptions\GoogleNotConnectedException;
use App\Models\DriveFile;
use App\Models\User;
use App\Services\DriveStorageService;
use App\Support\DriveDestination;
use RuntimeException;

/**
 * Doble de DriveStorageService para las pruebas de gastos: guarda los
 * registros en la base de pruebas, sin Google ni disco. La capa real de
 * Drive tiene sus propias pruebas (GoogleDriveTest).
 */
class FakeDriveStorage extends DriveStorageService
{
    public bool $connected = true;

    /** true: el archivo queda "pendiente" (Drive falló, el temporal existe). */
    public bool $deferUpload = false;

    /** true: store() falla sin dejar registro. */
    public bool $failHard = false;

    /** @var array<int,array{from:?array,to:array}> */
    public array $relocations = [];

    /** @var array<string,string> contenido por clave de idempotencia */
    public array $contentsByKey = [];

    public int $storeCalls = 0;

    public function __construct() {}

    public function store(User $user, array $input): DriveFile
    {
        $this->storeCalls++;

        if (!$this->connected) {
            throw new GoogleNotConnectedException('Google Drive no está conectado.');
        }

        if ($this->failHard) {
            throw new DriveApiException('Drive caído.', 503, true);
        }

        $key = $this->key($input['idempotency_key']);

        $existing = DriveFile::where('user_id', $user->id)->where('idempotency_key', $key)->first();

        if ($existing) {
            return $existing;
        }

        /** @var DriveDestination $dest */
        $dest = $input['destination'];
        $contents = (string) $input['contents'];
        $this->contentsByKey[$key] = $contents;

        $record = DriveFile::create([
            'user_id' => $user->id,
            'idempotency_key' => $key,
            'category' => $dest->category,
            'original_name' => $input['name'],
            'drive_name' => 'fake_' . $input['name'],
            'drive_path' => array_merge(['Dayana Assistant'], $dest->relative),
            'mime_type' => 'image/jpeg',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'status' => $this->deferUpload ? DriveFile::PENDING : DriveFile::UPLOADED,
            'drive_file_id' => $this->deferUpload ? null : 'fake-' . substr(sha1($key), 0, 8),
        ]);

        return $record;
    }

    public function recordFor(User $user, string $givenKey): ?DriveFile
    {
        return DriveFile::where('user_id', $user->id)
            ->where('idempotency_key', $this->key($givenKey))
            ->first();
    }

    public function relocate(User $user, DriveFile $record, DriveDestination $destination): DriveFile
    {
        $this->relocations[] = [
            'from' => $record->drive_path,
            'to' => $destination->relative,
        ];

        $record->update([
            'drive_path' => array_merge(['Dayana Assistant'], $destination->relative),
        ]);

        return $record->fresh();
    }

    public function contents(User $user, DriveFile $record): string
    {
        $c = $this->contentsByKey[$record->idempotency_key] ?? null;

        if ($c === null) {
            throw new RuntimeException('El comprobante no está disponible.');
        }

        return $c;
    }

    protected function key(string $given): string
    {
        return 'k:' . hash('sha256', $given);
    }
}
