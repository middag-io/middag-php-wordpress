<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Files;

use FilesystemIterator;
use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\ContentsChangedException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\DigestMismatchException;
use Middag\Framework\Filesystem\UnsafeStoreException;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Http\Response\FileResponse;
use Middag\Framework\Tests\Cases\Files\App\src\Services;
use Middag\Framework\Tests\Cases\Files\Disk;
use Middag\Ui\Form\FieldMessage;
use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\Site;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * A file enters by the field of a form, is kept by the private store that a
 * service of a plugin receives, and leaves by {@see FileResponse}.
 *
 * The library has no table of files: its name and its path are of the
 * application. Here the path is the customer and the id of the case, so a file
 * exists when the store says so. What the library does not answer is not in the answer.
 */
final class FilesAdapter
{
    private readonly Services $services;

    private readonly string $root;

    /** @var array<string, string> path => the name that came with the file, which an application keeps in a row */
    private array $names = [];

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $folder)
    {
        Disk::of([]);
        // The store is refused in a folder for temporary files, where the plugin of a case is.
        $this->root = getenv('CASES_UPLOADS') . '/store-' . bin2hex(random_bytes(4));
        Site::start(new Plugin($folder, code: ['Middag\Framework\Tests\Cases\Files\App\src\\' => FrameworkCases::folder() . '/Files/App/src'], entries: [Services::class], services: function (ContainerBuilder $builder): void {
            $builder->register(FilesystemInterface::class, WpPrivateFilesystem::class)->setArguments(['proof', $this->root]);
        }));
        $this->services = CaseKernel::get(Services::class);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function put(array $step): array
    {
        $sent = $this->folder . '/sent-' . bin2hex(random_bytes(4));
        file_put_contents($sent, $step['body']);
        $upload = new UploadedFile($sent, $step['name'], test: true);
        $errors = $this->errorsOf($upload, array_keys($this->suite['types']));

        if ($errors !== []) {
            $error = is_array($errors['file']) ? $errors['file'][0] : $errors['file'];

            return ['error' => match ($error instanceof FieldMessage ? $error->key : null) {
                'validation.file.empty', 'validation.required' => 'empty',
                'validation.file.too_large' => 'too_large',
                'validation.file.invalid_type' => 'type_not_allowed',
                default => json_encode($error, JSON_THROW_ON_ERROR),
            }];
        }

        // The store refuses a name with no extension.
        $path = self::pathOf($step);
        $answer = $this->attempt($step, fn () => $this->services->files->write($path, $step['body'], sha256: $step['digest'] ?? null));

        if ($answer !== []) {
            return $answer;
        }

        $this->names[$path] = $upload->getClientOriginalName();
        $kept = $this->services->files->open($path);
        $size = $kept->size();
        $kept->close();

        return ['stored' => true, 'size' => $size, 'type' => $this->typeOf($upload)];
    }

    /**
     * What a module can say is that this answer is a picture that the page shows, so
     * it says it of a file of a type that it opens. The library decides if it is one.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function get(array $step): array
    {
        $path = self::pathOf($step);

        if (!$this->services->files->exists($path)) {
            return ['error' => 'not_found'];
        }

        $file = $this->services->files->open($path);
        $type = $this->typeByName($this->names[$path]);
        $response = match (true) {
            !in_array($type, $step['module_opens'] ?? [], true) => FileResponse::download($file, $this->names[$path]),
            $type === 'application/pdf' => FileResponse::pdf($file, $this->names[$path]),
            default => FileResponse::picture($file, $this->names[$path]),
        };
        $body = '';
        // One buffer for the answer, and one that the answer empties after each piece.
        ob_start(static function (string $piece) use (&$body): string {
            $body .= $piece;

            return '';
        });
        $response->sendContent();
        ob_end_clean();
        $disposition = HeaderUtils::split((string) $response->headers->get('Content-Disposition'), ';=');
        $names = HeaderUtils::combine(array_slice($disposition, 1));
        $cache = array_map(trim(...), explode(',', (string) $response->headers->get('Cache-Control')));
        rsort($cache);

        return [
            'body' => $body,
            'disposition' => $disposition[0][0],
            'filename' => isset($names['filename*']) ? rawurldecode(substr($names['filename*'], strlen("utf-8''"))) : $names['filename'],
            'sniff' => $response->headers->get('X-Content-Type-Options') !== 'nosniff',
            'cache' => implode(', ', $cache),
        ];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function store(array $step): array
    {
        $files = is_dir($this->root) ? array_values(array_map(
            static fn (SplFileInfo $file): string => $file->getFilename(),
            array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS)), false), static fn (SplFileInfo $file): bool => $file->isFile()),
        )) : [];
        // What keeps the web server out of the folder is not a file of anybody.
        $files = array_diff($files, ['index.php', '.htaccess', 'web.config']);
        $temporary = array_filter($files, static fn (string $name): bool => str_starts_with($name, '.wp-store-'));

        return ['objects' => count($files) - count($temporary), 'temporary' => count($temporary)];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function write(array $step): array
    {
        $accepts = $step['accepts_risk'] ?? false;
        $store = new WpPrivateFilesystem('proof', $this->root, acceptNotInOneStep: $accepts, acceptNotWhole: $accepts);
        $answer = $this->attempt($step, static fn () => $store->write($step['path'], $step['body'], $step['replace'] ?? false));

        return $answer === [] ? ['written' => true] : $answer;
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function read(array $step): array
    {
        return $this->services->files->exists($step['path']) ? ['body' => $this->services->files->read($step['path'])] : ['error' => 'not_found'];
    }

    /** @param array<string, mixed> $step The store refuses a name with no extension. */
    private static function pathOf(array $step): string
    {
        return "{$step['customer']}/{$step['id']}.bin";
    }

    /**
     * @param list<string> $types the types that the form accepts
     *
     * @return array<string, mixed>
     */
    private function errorsOf(UploadedFile $upload, array $types): array
    {
        $field = FieldFactory::file('file')->required()->accept($types)->maxSize($this->suite['limit_bytes']);

        return $this->services->validator->validate([$field], ['file' => $upload]);
    }

    /** The library says no type: it accepts the file for one or refuses it. So each one is asked for by itself. */
    private function typeOf(UploadedFile $upload): string
    {
        return implode(', ', array_filter(array_keys($this->suite['types']), fn (string $type): bool => $this->errorsOf($upload, [$type]) === []));
    }

    /** What a module knows of a file that it opens: the type of the extension, in the file of cases. */
    private function typeByName(string $name): ?string
    {
        return array_key_first(array_filter($this->suite['types'], static fn (array $type): bool => in_array(pathinfo($name, PATHINFO_EXTENSION), $type['extensions'], true)));
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array{error?: string}
     */
    private function attempt(array $step, callable $write): array
    {
        Disk::of($step);

        try {
            if (Disk::$stops) {
                return self::inAProcessThatDies($write);
            }

            $write();
        } catch (MiddagConflictException) {
            return ['error' => 'conflict'];
        } catch (ContentsChangedException) {
            // The cases have one word for what is not what was announced and for what changed on the way.
            return ['error' => DigestMismatchException::DIGEST_MISMATCH];
        } catch (DigestMismatchException|UnsafeStoreException $exception) {
            return ['error' => $exception->getErrorCode()];
        } catch (MiddagInfrastructureException $exception) {
            return ['error' => $exception->getMessage()];
        } finally {
            Disk::of([]);
        }

        return [];
    }

    /** @return array{error: string} */
    private static function inAProcessThatDies(callable $write): array
    {
        $child = pcntl_fork();

        if ($child === 0) {
            try {
                $write();
            } finally {
                // It did not die where the case says, and it is not the process of the tests.
                posix_kill(posix_getpid(), SIGTERM);
            }
        }

        pcntl_waitpid($child, $status);

        return ['error' => pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL ? 'died' : 'it did not die'];
    }
}
