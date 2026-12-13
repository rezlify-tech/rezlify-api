<?php

namespace App\Support;

use App\Models\SermonBook;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Makes a sermon book's PDF with Typst. The finished file is kept and reused until the book changes. */
class BookPdf
{
    /** Tests replace this to avoid running Typst: fn(array $command, string $dir): array{0:int,1:string}. */
    public static ?\Closure $runner = null;

    public static function bin(): string
    {
        return (string) config('services.typst.bin', 'typst');
    }

    /** The kept PDF's path on the private disk, or null when none is current. */
    public static function current(SermonBook $book): ?string
    {
        $path = "{$book->imageDir()}/book.pdf";
        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            return null;
        }
        $stamp = $disk->lastModified($path);

        return $book->updated_at && $stamp >= $book->updated_at->getTimestamp() ? $path : null;
    }

    /** Builds the PDF (or reuses the current one) and returns its path on the private disk. */
    public static function make(SermonBook $book): string
    {
        if ($path = self::current($book)) {
            return $path;
        }

        $dir = sys_get_temp_dir().'/book-'.Str::lower(Str::random(12));
        if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('The book could not be prepared.');
        }

        try {
            $disk = Storage::disk('local');
            $cover = self::copy($book, 'coverprint', $dir, 'cover');
            $back = self::copy($book, 'backprint', $dir, 'back');
            file_put_contents("{$dir}/book.typ", BookTypst::source([
                'title' => $book->title,
                'subtitle' => $book->subtitle,
                'author' => $book->author,
                'design' => $book->design,
                'settings' => $book->settings ?? [],
                'chapters' => $book->chapters ?? [],
            ], $cover, $back));

            $cmd = [self::bin(), 'compile', '--root', $dir, "{$dir}/book.typ", "{$dir}/book.pdf"];
            if ($fonts = config('services.typst.fonts')) {
                array_splice($cmd, 2, 0, ['--font-path', $fonts]);
            }
            [$code, $out] = self::run($cmd, $dir);
            if ($code !== 0 || ! is_file("{$dir}/book.pdf")) {
                report(new RuntimeException('Typst failed: '.Str::limit($out, 800)));
                throw new RuntimeException('The PDF could not be made right now. Please try again in a moment.');
            }

            $path = "{$book->imageDir()}/book.pdf";
            $disk->put($path, file_get_contents("{$dir}/book.pdf"));

            return $path;
        } finally {
            foreach (glob("{$dir}/*") ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    /** Puts a saved cover picture (JPG or PNG) next to the source and returns its file name, or null when there is none. */
    private static function copy(SermonBook $book, string $slot, string $dir, string $name): ?string
    {
        $path = $book->imagePath($slot);
        $ext = $path ? pathinfo($path, PATHINFO_EXTENSION) : '';
        if (! $path || ! in_array($ext, ['jpg', 'png'], true)) {
            return null;
        }
        file_put_contents("{$dir}/{$name}.{$ext}", Storage::disk('local')->get($path));

        return "{$name}.{$ext}";
    }

    /** @return array{0:int,1:string} */
    private static function run(array $cmd, string $dir): array
    {
        if (self::$runner) {
            return (self::$runner)($cmd, $dir);
        }
        try {
            $p = new Process($cmd, $dir, null, null, 120);
            $p->run();

            return [$p->getExitCode() ?? 1, $p->getErrorOutput().$p->getOutput()];
        } catch (\Throwable $e) {
            return [127, $e->getMessage()];
        }
    }
}
