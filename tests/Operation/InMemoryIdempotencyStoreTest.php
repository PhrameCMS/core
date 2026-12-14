<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Operation;

use PhrameCms\Core\Exception\IdempotencyConflictException;
use PhrameCms\Core\Operation\InMemoryIdempotencyStore;
use PhrameCms\Core\Operation\OperationResult;
use PHPUnit\Framework\TestCase;

final class InMemoryIdempotencyStoreTest extends TestCase
{
    public function testReturnsNullWhenEntryDoesNotExist(): void
    {
        $store = new InMemoryIdempotencyStore();

        self::assertNull($store->get('user:1', 'entity.create', 'key-1'));
        self::assertNull($store->get('user:1', 'entity.create', 'key-1', hash('sha256', '{}')));
    }

    public function testReplaysMatchingInputHashAndIsolatesTuplesWithoutDelimiterCollisions(): void
    {
        $store = new InMemoryIdempotencyStore();
        $hashA = hash('sha256', '{"a":1}');
        $hashB = hash('sha256', '{"b":2}');
        $resultA = new OperationResult(data: ['source' => 'A']);
        $resultB = new OperationResult(data: ['source' => 'B']);
        $resultC = new OperationResult(data: ['source' => 'C']);

        $store->put('a:b', 'c', 'd', $resultA, $hashA);
        $store->put('a', 'b:c', 'd', $resultB, $hashB);
        $store->put('a:b', 'c', 'd2', $resultC, $hashB);

        self::assertSame($resultA, $store->get('a:b', 'c', 'd', $hashA));
        self::assertSame($resultB, $store->get('a', 'b:c', 'd', $hashB));
        self::assertSame($resultC, $store->get('a:b', 'c', 'd2', $hashB));
        self::assertNull($store->get('a', 'b', 'c:d', $hashA));
        // Backward-compatible null-hash lookup succeeds against hashed entry.
        self::assertSame($resultA, $store->get('a:b', 'c', 'd'));
    }

    public function testGetRejectsMismatchedInputHashWithoutMutatingStoredResult(): void
    {
        $store = new InMemoryIdempotencyStore();
        $hashA = hash('sha256', '{"title":"Alpha"}');
        $hashB = hash('sha256', '{"title":"Beta"}');
        $resultA = new OperationResult(data: ['id' => '1']);

        $store->put('user:1', 'entity.create', 'k-1', $resultA, $hashA);

        try {
            $store->get('user:1', 'entity.create', 'k-1', $hashB);
            self::fail('Expected IdempotencyConflictException.');
        } catch (IdempotencyConflictException $e) {
            self::assertSame('entity.create', $e->operation());
            self::assertSame('k-1', $e->idempotencyKey());
            self::assertStringContainsString('k-1', $e->getMessage());
            self::assertStringContainsString('entity.create', $e->getMessage());
        }

        // Original entry remains intact.
        self::assertSame($resultA, $store->get('user:1', 'entity.create', 'k-1', $hashA));
    }

    public function testGetWithNonNullHashRejectsEntryStoredWithoutHash(): void
    {
        $store = new InMemoryIdempotencyStore();
        $result = new OperationResult(data: ['legacy' => true]);

        $store->put('user:1', 'entity.create', 'legacy-key', $result);

        self::assertSame($result, $store->get('user:1', 'entity.create', 'legacy-key'));

        $this->expectException(IdempotencyConflictException::class);
        $store->get('user:1', 'entity.create', 'legacy-key', hash('sha256', '{}'));
    }

    public function testPutEnforcesHashConsistencyAndNeverOverwritesOnMismatch(): void
    {
        $store = new InMemoryIdempotencyStore();
        $hashA = hash('sha256', '{"a":1}');
        $hashB = hash('sha256', '{"a":2}');
        $resultFirst = new OperationResult(data: ['version' => 1]);
        $resultSecond = new OperationResult(data: ['version' => 2]);

        $store->put('user:1', 'entity.update', 'k-same', $resultFirst, $hashA);

        // Re-putting with identical hash is a safe no-op that preserves the first stored result.
        $store->put('user:1', 'entity.update', 'k-same', $resultSecond, $hashA);
        self::assertSame($resultFirst, $store->get('user:1', 'entity.update', 'k-same', $hashA));

        // Re-putting with a different hash throws and does not overwrite.
        try {
            $store->put('user:1', 'entity.update', 'k-same', $resultSecond, $hashB);
            self::fail('Expected IdempotencyConflictException on mismatched put().');
        } catch (IdempotencyConflictException $e) {
            self::assertSame('entity.update', $e->operation());
            self::assertSame('k-same', $e->idempotencyKey());
        }

        self::assertSame($resultFirst, $store->get('user:1', 'entity.update', 'k-same', $hashA));
    }

    public function testPutRejectsMixedNullAndHashedOverwritesWhileAllowingLegacyNullOverwrite(): void
    {
        $store = new InMemoryIdempotencyStore();
        $hashA = hash('sha256', '{"a":1}');
        $resultFirst = new OperationResult(data: ['version' => 1]);
        $resultSecond = new OperationResult(data: ['version' => 2]);

        // Re-putting with null hash over a hashed entry throws and does not overwrite.
        $store->put('user:1', 'entity.update', 'k-hashed', $resultFirst, $hashA);

        try {
            $store->put('user:1', 'entity.update', 'k-hashed', $resultSecond, null);
            self::fail('Expected IdempotencyConflictException when overwriting hashed entry with null hash.');
        } catch (IdempotencyConflictException) {
        }

        self::assertSame($resultFirst, $store->get('user:1', 'entity.update', 'k-hashed', $hashA));

        // Re-putting with a non-null hash over an unhashed entry throws and preserves the original entry.
        $store->put('user:1', 'entity.update', 'k-unhashed', $resultFirst);

        try {
            $store->put('user:1', 'entity.update', 'k-unhashed', $resultSecond, $hashA);
            self::fail('Expected IdempotencyConflictException when overwriting unhashed entry with hashed entry.');
        } catch (IdempotencyConflictException) {
        }

        self::assertSame($resultFirst, $store->get('user:1', 'entity.update', 'k-unhashed'));

        // Legacy null-hash overwrite over null-hash entry remains allowed.
        $store->put('user:1', 'entity.update', 'k-unhashed', $resultSecond);
        self::assertSame($resultSecond, $store->get('user:1', 'entity.update', 'k-unhashed'));
    }
}
