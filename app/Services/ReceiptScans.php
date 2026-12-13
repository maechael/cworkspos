<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Receipt photos waiting to be read. Reading takes up to a minute or so, and `php artisan serve` on Windows
 * answers one request at a time, so it runs in a process of its own: otherwise every cashier would wait for it.
 * Each scan is a folder in storage/app/private/receipts, with the photos until they are read and then the answer.
 */
class ReceiptScans
{
    /** Longer than the reader's own time limits, so a reading that died doesn't look busy forever. */
    private const GIVE_UP_SECONDS = 280;

    /** @param  \Illuminate\Http\UploadedFile[]  $photos */
    public function start(array $photos, int $userId): string
    {
        $this->prune();
        $id = (string) Str::uuid();
        File::ensureDirectoryExists($this->path($id));
        foreach (array_values($photos) as $i => $photo) {
            $photo->move($this->path($id), 'photo-'.$i);
        }
        $this->put($id, 'scan', ['user_id' => $userId, 'started_at' => time()]);
        $this->launch($id);

        return $id;
    }

    /** Reads the photos, then deletes them. Runs in the background process. */
    public function run(string $id, ReceiptReader $reader): void
    {
        try {
            $photos = File::glob($this->path($id).'/photo-*');
            if (! $photos) {
                return; // already read, or not a scan
            }
            $answer = ['receipt' => $reader->read($photos)];
        } catch (ReceiptException $e) {
            if ($e->getPrevious()) {
                report($e->getPrevious());
            }
            $answer = ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            report($e);
            $answer = ['error' => 'The receipt couldn\'t be read. Try again.'];
        }

        File::delete(File::glob($this->path($id).'/photo-*'));
        if (is_dir($this->path($id))) {
            $this->put($id, 'answer', $answer);
        }
    }

    /** ['receipt' => …], ['error' => …], [] while it is still being read, or null when this person has no such scan. */
    public function answer(string $id, int $userId): ?array
    {
        $scan = $this->get($id, 'scan');
        if (! $scan || $scan['user_id'] !== $userId) {
            return null;
        }
        $late = time() - $scan['started_at'] > self::GIVE_UP_SECONDS;

        return $this->get($id, 'answer') ?? ($late ? ['error' => 'Reading the receipt took too long. Try again.'] : []);
    }

    protected function launch(string $id): void
    {
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $command = '"'.$php.'" "'.base_path('artisan').'" receipt:read '.$id;

        if (PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start "" /B '.$command.' > NUL 2>&1', 'r'));
        } else {
            exec($command.' > /dev/null 2>&1 &');
        }
    }

    /** Photos and answers nobody came back for. */
    private function prune(): void
    {
        foreach (File::isDirectory($this->path()) ? File::directories($this->path()) : [] as $folder) {
            if (filemtime($folder) < time() - 3600) {
                File::deleteDirectory($folder);
            }
        }
    }

    private function path(string $id = ''): string
    {
        return storage_path('app/private/receipts'.($id === '' ? '' : '/'.$id));
    }

    private function get(string $id, string $name): ?array
    {
        $file = $this->path($id)."/{$name}.json";

        return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    }

    private function put(string $id, string $name, array $data): void
    {
        // Written to another name first, so a half-written file is never read
        $file = $this->path($id)."/{$name}.json";
        file_put_contents($file.'.new', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        rename($file.'.new', $file);
    }
}
