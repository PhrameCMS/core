<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Exception;

use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\CircularDependencyException;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\DomainErrorCategory;
use PhrameCms\Core\Exception\IdempotencyConflictException;
use PhrameCms\Core\Exception\MissingDependencyException;
use PhrameCms\Core\Exception\NotFoundException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;

final class ExceptionsTest extends TestCase
{
    public function testExceptionHierarchyAndPsr11Interfaces(): void
    {
        $core = new CoreException('core');
        self::assertInstanceOf(RuntimeException::class, $core);

        $container = new ContainerException('container');
        self::assertInstanceOf(CoreException::class, $container);
        self::assertInstanceOf(ContainerExceptionInterface::class, $container);

        $notFound = new NotFoundException('not found');
        self::assertInstanceOf(ContainerException::class, $notFound);
        self::assertInstanceOf(ContainerExceptionInterface::class, $notFound);
        self::assertInstanceOf(NotFoundExceptionInterface::class, $notFound);
        self::assertNull($notFound->serviceId());

        $circular = new CircularDependencyException('cycle');
        self::assertInstanceOf(ContainerException::class, $circular);
        self::assertInstanceOf(ContainerExceptionInterface::class, $circular);
        self::assertSame([], $circular->cycle());

        $missing = new MissingDependencyException('missing');
        self::assertInstanceOf(CoreException::class, $missing);
        self::assertNull($missing->module());
        self::assertNull($missing->missingDependency());

        $auth = new AuthorizationException('denied');
        self::assertInstanceOf(CoreException::class, $auth);
        self::assertNull($auth->actorId());
        self::assertNull($auth->operation());
        self::assertSame([], $auth->requiredPermissions());

        $validation = new ValidationException('invalid');
        self::assertInstanceOf(CoreException::class, $validation);

        $idempotencyConflict = new IdempotencyConflictException();
        self::assertInstanceOf(ValidationException::class, $idempotencyConflict);
        self::assertInstanceOf(CoreException::class, $idempotencyConflict);
        self::assertNull($idempotencyConflict->operation());
        self::assertNull($idempotencyConflict->idempotencyKey());
        self::assertCount(1, $idempotencyConflict->errors());
        self::assertSame('idempotencyKey', $idempotencyConflict->errors()[0]->keyword);

        $opNotFound = new OperationNotFoundException('missing op');
        self::assertInstanceOf(CoreException::class, $opNotFound);
        self::assertNull($opNotFound->operation());
    }

    public function testNamedExceptionFactories(): void
    {
        $previous = new RuntimeException('root cause');

        $notFound = NotFoundException::forService('phrame.clock', 404, $previous);
        self::assertSame('Service "phrame.clock" was not found in the container.', $notFound->getMessage());
        self::assertSame('phrame.clock', $notFound->serviceId());
        self::assertSame(404, $notFound->getCode());
        self::assertSame($previous, $notFound->getPrevious());

        $cycle = CircularDependencyException::fromCycle(['a', 'b', 'a'], 500, $previous);
        self::assertSame('Circular dependency detected: a -> b -> a.', $cycle->getMessage());
        self::assertSame(['a', 'b', 'a'], $cycle->cycle());
        self::assertSame(500, $cycle->getCode());
        self::assertSame($previous, $cycle->getPrevious());

        $emptyCycle = CircularDependencyException::fromCycle([]);
        self::assertSame('Circular dependency detected.', $emptyCycle->getMessage());

        $missing = MissingDependencyException::forModule('entity', 'database', 1, $previous);
        self::assertSame('Module "entity" requires missing dependency "database".', $missing->getMessage());
        self::assertSame('entity', $missing->module());
        self::assertSame('database', $missing->missingDependency());
        self::assertSame(1, $missing->getCode());
        self::assertSame($previous, $missing->getPrevious());

        $auth = AuthorizationException::denied(
            actorId: 'agent:1',
            operation: 'config.import',
            requiredPermissions: ['config.write', 'admin'],
            reason: 'Missing agent scope.',
            code: 403,
            previous: $previous,
        );
        self::assertSame(
            'Actor "agent:1" is not authorized to execute operation "config.import". Required permissions: config.write, admin. Missing agent scope.',
            $auth->getMessage(),
        );
        self::assertSame('agent:1', $auth->actorId());
        self::assertSame('config.import', $auth->operation());
        self::assertSame(['config.write', 'admin'], $auth->requiredPermissions());
        self::assertSame(403, $auth->getCode());
        self::assertSame($previous, $auth->getPrevious());

        $authMinimal = AuthorizationException::denied('user:2', 'entity.delete');
        self::assertSame(
            'Actor "user:2" is not authorized to execute operation "entity.delete".',
            $authMinimal->getMessage(),
        );

        $opNotFound = OperationNotFoundException::forOperation('entity.purge', 404, $previous);
        self::assertSame('Operation "entity.purge" is not registered.', $opNotFound->getMessage());
        self::assertSame('entity.purge', $opNotFound->operation());
        self::assertSame(404, $opNotFound->getCode());
        self::assertSame($previous, $opNotFound->getPrevious());

        $conflict = IdempotencyConflictException::forKey('entity.create', 'idem-42', 409, $previous);
        self::assertSame(
            'Idempotency key "idem-42" was already used for operation "entity.create" with a different input payload.',
            $conflict->getMessage(),
        );
        self::assertSame('entity.create', $conflict->operation());
        self::assertSame('idem-42', $conflict->idempotencyKey());
        self::assertSame(409, $conflict->getCode());
        self::assertSame($previous, $conflict->getPrevious());
        self::assertCount(1, $conflict->errors());
        self::assertSame('idempotencyKey', $conflict->errors()[0]->keyword);
    }

    public function testDomainErrorCategoryBackedValues(): void
    {
        self::assertSame('not_found', DomainErrorCategory::NotFound->value);
        self::assertSame('conflict', DomainErrorCategory::Conflict->value);
        self::assertSame('invalid_input', DomainErrorCategory::InvalidInput->value);
        self::assertSame('invalid_state', DomainErrorCategory::InvalidState->value);
        self::assertCount(4, DomainErrorCategory::cases());
    }
}
