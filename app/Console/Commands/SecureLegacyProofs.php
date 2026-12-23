<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

#[Signature('proofs:secure {--apply : Move legacy proof files into private storage}')]
#[Description('Secure existing payment and transfer proofs without losing file data')]
class SecureLegacyProofs extends Command
{
    public function handle(): int
    {
        $publicDisk = Storage::disk('public');
        $privateDisk = Storage::disk('private');
        $proofPaths = collect(['stockout-payment-proof', 'transfer-proofs'])
            ->flatMap(fn (string $directory): array => $publicDisk->allFiles($directory))
            ->values();

        if ($proofPaths->isEmpty()) {
            $this->info('Tidak ada bukti lama di penyimpanan publik.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            $this->warn('Mode pratinjau: '.$proofPaths->count().' berkas bukti akan dipindahkan.');
            $this->line('Jalankan ulang dengan --apply untuk memindahkan dan memverifikasi berkas.');

            return self::SUCCESS;
        }

        foreach ($proofPaths as $proofPath) {
            if (! $privateDisk->exists($proofPath)) {
                $stream = $publicDisk->readStream($proofPath);
                if (! is_resource($stream)) {
                    throw new RuntimeException('Bukti publik tidak dapat dibaca: '.$proofPath);
                }

                try {
                    if (! $privateDisk->writeStream($proofPath, $stream)) {
                        throw new RuntimeException('Bukti tidak dapat disalin ke penyimpanan privat: '.$proofPath);
                    }
                } finally {
                    fclose($stream);
                }
            }

            if (! hash_equals(
                $this->checksum($publicDisk, $proofPath),
                $this->checksum($privateDisk, $proofPath)
            )) {
                $this->error('Verifikasi gagal; berkas publik dibiarkan utuh: '.$proofPath);

                return self::FAILURE;
            }

            if (! $publicDisk->delete($proofPath) && $publicDisk->exists($proofPath)) {
                throw new RuntimeException('Berkas privat sudah terverifikasi tetapi salinan publik gagal dihapus: '.$proofPath);
            }

            $this->info('Bukti dipindahkan dan diverifikasi: '.$proofPath);
        }

        return self::SUCCESS;
    }

    private function checksum(FilesystemAdapter $disk, string $path): string
    {
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException('Bukti tidak dapat dibaca untuk diverifikasi: '.$path);
        }

        try {
            $context = hash_init('sha256');
            if (hash_update_stream($context, $stream) === false) {
                throw new RuntimeException('Bukti gagal diverifikasi: '.$path);
            }

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }
}
