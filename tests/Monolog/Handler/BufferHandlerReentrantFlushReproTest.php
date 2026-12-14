<?php declare(strict_types=1);

namespace Monolog\Handler;

use Monolog\Level;
use Monolog\LogRecord;

/**
 * Regression test for BufferHandler::flush() re-entrancy:
 * clearing the buffer after handleBatch() silently drops records logged
 * during flush and triggers infinite recursion when flushOnOverflow is true.
 */
final class BufferHandlerReentrantFlushReproTest extends \Monolog\Test\MonologTestCase
{
    public function testRecordLoggedDuringFlushIsNotLost(): void
    {
        $bufferHandler = null;
        $batches = [];
        $reentered = false;
        $reentrantRecord = $this->getRecord(Level::Warning, 'reentrant-during-flush');

        $inner = new class($bufferHandler, $batches, $reentered, $reentrantRecord) extends AbstractHandler {
            public function __construct(
                private mixed &$bufferHandler,
                private array &$batches,
                private bool &$reentered,
                private LogRecord $reentrantRecord,
            ) {
                parent::__construct();
            }

            public function handle(LogRecord $record): bool
            {
                return false;
            }

            public function handleBatch(array $records): void
            {
                $this->batches[] = array_map(static fn (LogRecord $r): string => $r->message, $records);
                if (!$this->reentered) {
                    $this->reentered = true;
                    $this->bufferHandler->handle($this->reentrantRecord);
                }
            }
        };

        $bufferHandler = new BufferHandler($inner, 0);
        $bufferHandler->handle($this->getRecord(Level::Info, 'initial-record'));
        $bufferHandler->flush();
        $bufferHandler->flush();

        $this->assertSame(
            [['initial-record'], ['reentrant-during-flush']],
            $batches
        );
    }

    public function testFlushOnOverflowDoesNotRecurseInfinitelyOnReentrantLog(): void
    {
        $bufferHandler = null;
        $batches = [];
        $reentered = false;
        $depth = 0;
        $reentrantRecord = $this->getRecord(Level::Warning, 'reentrant-overflow');

        $inner = new class($bufferHandler, $batches, $reentered, $depth, $reentrantRecord) extends AbstractHandler {
            public function __construct(
                private mixed &$bufferHandler,
                private array &$batches,
                private bool &$reentered,
                private int &$depth,
                private LogRecord $reentrantRecord,
            ) {
                parent::__construct();
            }

            public function handle(LogRecord $record): bool
            {
                return false;
            }

            public function handleBatch(array $records): void
            {
                if (++$this->depth > 5) {
                    throw new \RuntimeException('Infinite flush recursion detected');
                }
                $this->batches[] = array_map(static fn (LogRecord $r): string => $r->message, $records);
                if (!$this->reentered) {
                    $this->reentered = true;
                    $this->bufferHandler->handle($this->reentrantRecord);
                }
                --$this->depth;
            }
        };

        $bufferHandler = new BufferHandler($inner, 1, Level::Debug, true, true);
        $bufferHandler->handle($this->getRecord(Level::Info, 'first'));
        // Adding a second record triggers flushOnOverflow on 'first'
        $bufferHandler->handle($this->getRecord(Level::Info, 'second'));
        $bufferHandler->flush();

        $all = array_merge(...$batches);
        $this->assertSame(['first', 'reentrant-overflow', 'second'], $all);
    }
}

