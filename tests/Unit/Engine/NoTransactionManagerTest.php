<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Engine;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * D18 test (7): the library defines no transaction manager of its own. Transactions are run only through the
 * persistence package's runner (library ownership) or belong to the consumer; no `src` file starts, commits or
 * rolls back a transaction itself.
 */
final class NoTransactionManagerTest extends TestCase
{
    private const string FORBIDDEN = '/(->|::)\s*(beginTransaction|commit|rollBack)\s*\(|\b(START\s+TRANSACTION|SAVEPOINT|RELEASE\s+SAVEPOINT)\b|\bBEGIN\b\s*[;\'"]|\bCOMMIT\b\s*[;\'"]|\bROLLBACK\b\s*[;\'"]/i';

    /** @return list<string> */
    private function sources(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    public function testNoSourceFileStartsCommitsOrRollsBackATransaction(): void
    {
        $files = $this->sources();
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            // Doc comments may mention the words; only executable code counts.
            $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $code);

            self::assertSame(0, preg_match(self::FORBIDDEN, $code), basename($file) . ' must not manage a transaction itself.');
        }
    }

    public function testNoClassIsNamedOrDeclaredAsATransactionManager(): void
    {
        foreach ($this->sources() as $file) {
            $code = (string) file_get_contents($file);

            self::assertSame(0, preg_match('/\b(class|interface|trait)\s+\w*Transaction(Manager|Handler|Coordinator)\w*/i', $code), basename($file));
        }
    }

    public function testTheCheckWouldCatchAHomemadeTransaction(): void
    {
        foreach (['$pdo->beginTransaction();', '$this->pdo->commit();', '$db->rollBack();', '$pdo->exec("START TRANSACTION");', '$p->exec(\'SAVEPOINT a\');'] as $line) {
            self::assertSame(1, preg_match(self::FORBIDDEN, $line), $line);
        }
    }
}
