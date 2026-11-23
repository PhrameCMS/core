<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Event;

use InvalidArgumentException;
use PhrameCms\Core\Event\AlterEvent;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Tests\Event\Fixture\ConcreteEvent;
use PhrameCms\Core\Tests\Event\Fixture\DirectEventInterface;
use PhrameCms\Core\Tests\Event\Fixture\DomainEventInterface;
use PhrameCms\Core\Tests\Event\Fixture\GrandparentEvent;
use PhrameCms\Core\Tests\Event\Fixture\ParentEvent;
use PhrameCms\Core\Tests\Event\Fixture\ParentEventInterface;
use PhrameCms\Core\Tests\Event\Fixture\SchemaAlterEvent;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;
use RuntimeException;
use stdClass;

final class EventBusTest extends TestCase
{
    public function testImplementsPsr14Interfaces(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $alterEvent = new SchemaAlterEvent('article');

        self::assertInstanceOf(ListenerProviderInterface::class, $provider);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        self::assertInstanceOf(AlterEvent::class, $alterEvent);
        self::assertInstanceOf(StoppableEventInterface::class, $alterEvent);
        self::assertFalse($alterEvent->isPropagationStopped());
    }

    public function testPriorityOrderingAndFifoTieBreaking(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        /** @var list<string> $order */
        $order = [];

        $provider->addListener(ConcreteEvent::class, static function () use (&$order): void {
            $order[] = 'default-1';
        });
        $provider->addListener(ConcreteEvent::class, static function () use (&$order): void {
            $order[] = 'low';
        }, -10);
        $provider->addListener(ConcreteEvent::class, static function () use (&$order): void {
            $order[] = 'high-1';
        }, 100);
        $provider->addListener(ConcreteEvent::class, static function () use (&$order): void {
            $order[] = 'default-2';
        }, 0);
        $provider->addListener(ConcreteEvent::class, static function () use (&$order): void {
            $order[] = 'high-2';
        }, 100);
        $provider->addListener(ConcreteEvent::class, static function () use (&$order): void {
            $order[] = 'mid';
        }, 50);
        $provider->addListener(ConcreteEvent::class, static function () use (&$order): void {
            $order[] = 'low-2';
        }, -10);

        $event = new ConcreteEvent('created');
        $returned = $dispatcher->dispatch($event);

        self::assertSame($event, $returned);
        self::assertSame(
            ['high-1', 'high-2', 'mid', 'default-1', 'default-2', 'low', 'low-2'],
            $order,
        );
    }

    public function testMatchesExactClassParentClassesAndImplementedInterfaces(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        /** @var list<string> $called */
        $called = [];

        $provider->addListener(stdClass::class, static function () use (&$called): void {
            $called[] = 'unrelated';
        }, 1000);
        $provider->addListener(ParentEventInterface::class, static function () use (&$called): void {
            $called[] = 'parent-interface';
        }, 10);
        $provider->addListener(DomainEventInterface::class, static function () use (&$called): void {
            $called[] = 'domain-interface';
        }, 30);
        $provider->addListener(GrandparentEvent::class, static function () use (&$called): void {
            $called[] = 'grandparent-class';
        }, 20);
        $provider->addListener(ParentEvent::class, static function () use (&$called): void {
            $called[] = 'parent-class';
        }, 10);
        $provider->addListener(DirectEventInterface::class, static function () use (&$called): void {
            $called[] = 'direct-interface';
        }, 50);
        $provider->addListener(ConcreteEvent::class, static function () use (&$called): void {
            $called[] = 'concrete-class';
        }, 10);

        $dispatcher->dispatch(new ConcreteEvent('hierarchy'));

        self::assertSame(
            [
                'direct-interface',
                'domain-interface',
                'grandparent-class',
                'parent-interface',
                'parent-class',
                'concrete-class',
            ],
            $called,
        );
    }

    public function testParentEventDoesNotTriggerSubclassOrChildInterfaceListeners(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        /** @var list<string> $called */
        $called = [];

        $provider->addListener(ConcreteEvent::class, static function () use (&$called): void {
            $called[] = 'concrete';
        });
        $provider->addListener(DirectEventInterface::class, static function () use (&$called): void {
            $called[] = 'direct-interface';
        });
        $provider->addListener(ParentEvent::class, static function () use (&$called): void {
            $called[] = 'parent';
        });
        $provider->addListener(DomainEventInterface::class, static function () use (&$called): void {
            $called[] = 'domain-interface';
        });

        $dispatcher->dispatch(new ParentEvent('parent-only'));

        self::assertSame(['parent', 'domain-interface'], $called);
    }

    public function testStoppableEventStopsPropagationMidChain(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        /** @var list<string> $called */
        $called = [];

        $provider->addListener(SchemaAlterEvent::class, static function (SchemaAlterEvent $event) use (&$called): void {
            $called[] = 'first';
            $event->trace[] = 'first';
        }, 30);
        $provider->addListener(SchemaAlterEvent::class, static function (SchemaAlterEvent $event) use (&$called): void {
            $called[] = 'second-stopper';
            $event->trace[] = 'second-stopper';
            $event->stopPropagation();
        }, 20);
        $provider->addListener(SchemaAlterEvent::class, static function (SchemaAlterEvent $event) use (&$called): void {
            $called[] = 'third-should-not-run';
            $event->trace[] = 'third-should-not-run';
        }, 10);

        $event = new SchemaAlterEvent('node');
        $result = $dispatcher->dispatch($event);

        self::assertSame($event, $result);
        self::assertTrue($result->isPropagationStopped());
        self::assertSame(['first', 'second-stopper'], $called);
        self::assertSame(['first', 'second-stopper'], $result->trace);
    }

    public function testAlreadyStoppedEventSkipsProviderAndListeners(): void
    {
        $provider = new class implements ListenerProviderInterface {
            public bool $providerCalled = false;

            /**
             * @return list<callable>
             */
            public function getListenersForEvent(object $event): array
            {
                $this->providerCalled = true;

                return [
                    static function (): void {
                        throw new RuntimeException('Listener must not be called for already-stopped event.');
                    },
                ];
            }
        };

        $dispatcher = new EventDispatcher($provider);
        $event = new SchemaAlterEvent('article');
        $event->stopPropagation();

        $result = $dispatcher->dispatch($event);

        self::assertSame($event, $result);
        self::assertTrue($result->isPropagationStopped());
        self::assertFalse($provider->providerCalled);
    }

    public function testCustomStoppableEventInterfaceHaltsLazyProviderIteration(): void
    {
        $provider = new class implements ListenerProviderInterface {
            public bool $generatorAdvancedAfterStop = false;

            /**
             * @return iterable<callable>
             */
            public function getListenersForEvent(object $event): iterable
            {
                yield static function (object $e): void {
                    if ($e instanceof StoppableEventInterface && method_exists($e, 'stop')) {
                        $e->stop();
                    }
                };

                $this->generatorAdvancedAfterStop = true;

                yield static function (): void {};
            }
        };

        $customStoppable = new class implements StoppableEventInterface {
            private bool $stopped = false;

            public function isPropagationStopped(): bool
            {
                return $this->stopped;
            }

            public function stop(): void
            {
                $this->stopped = true;
            }
        };

        $dispatcher = new EventDispatcher($provider);
        $result = $dispatcher->dispatch($customStoppable);

        self::assertSame($customStoppable, $result);
        self::assertTrue($result->isPropagationStopped());
        self::assertFalse($provider->generatorAdvancedAfterStop);
    }

    public function testDispatchWithZeroRegisteredListenersReturnsEventUnchanged(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        $event = new stdClass();
        $event->payload = 'unchanged';

        $result = $dispatcher->dispatch($event);

        self::assertSame($event, $result);
        self::assertSame('unchanged', $result->payload);
        self::assertSame([], $provider->getListenersForEvent($event));
    }

    public function testMutableAlterEventModifiedSequentiallyByPrioritizedListeners(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        $provider->addListener(AlterEvent::class, static function (SchemaAlterEvent $event): void {
            $event->fields['audit_trail'] = ['type' => 'boolean', 'default' => true];
            $event->trace[] = 'global-alter-low';
        }, -5);

        $provider->addListener(SchemaAlterEvent::class, static function (SchemaAlterEvent $event): void {
            $event->fields['title'] = ['type' => 'string', 'required' => true];
            $event->trace[] = 'core-fields';
        }, 100);

        $provider->addListener(SchemaAlterEvent::class, static function (SchemaAlterEvent $event): void {
            $event->fields['title']['maxLength'] = 255;
            $event->fields['slug'] = ['type' => 'string', 'unique' => true];
            $event->trace[] = 'seo-module';
        }, 50);

        $provider->addListener(SchemaAlterEvent::class, static function (SchemaAlterEvent $event): void {
            $event->fields['slug']['pattern'] = '^[a-z0-9-]+$';
            $event->trace[] = 'validation-module';
        }, 50);

        $event = new SchemaAlterEvent('article');
        $result = $dispatcher->dispatch($event);

        self::assertSame($event, $result);
        self::assertFalse($result->isPropagationStopped());
        self::assertSame(
            ['core-fields', 'seo-module', 'validation-module', 'global-alter-low'],
            $result->trace,
        );
        self::assertSame(
            [
                'title' => ['type' => 'string', 'required' => true, 'maxLength' => 255],
                'slug' => ['type' => 'string', 'unique' => true, 'pattern' => '^[a-z0-9-]+$'],
                'audit_trail' => ['type' => 'boolean', 'default' => true],
            ],
            $result->fields,
        );
    }

    public function testSupportsDiverseCallableFormsAndPreservesIdentity(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        /** @var list<string> $calls */
        $calls = [];

        $invokable = new class {
            /** @var list<string> */
            public array $calls = [];

            public function __invoke(ConcreteEvent $event): void
            {
                $this->calls[] = 'invokable:' . $event->name;
            }
        };

        $handler = new class {
            /** @var list<string> */
            public array $calls = [];

            public function handle(ConcreteEvent $event): void
            {
                $this->calls[] = 'method:' . $event->name;
            }
        };

        $closure = static function (ConcreteEvent $event) use (&$calls): void {
            $calls[] = 'closure:' . $event->name;
        };

        $methodCallable = [$handler, 'handle'];

        $provider->addListener(ConcreteEvent::class, $invokable, 30);
        $provider->addListener(ConcreteEvent::class, $methodCallable, 20);
        $provider->addListener(ConcreteEvent::class, $closure, 10);

        $event = new ConcreteEvent('ping');
        $resolved = $provider->getListenersForEvent($event);

        self::assertSame([$invokable, $methodCallable, $closure], $resolved);

        $dispatcher->dispatch($event);

        self::assertSame(['invokable:ping'], $invokable->calls);
        self::assertSame(['method:ping'], $handler->calls);
        self::assertSame(['closure:ping'], $calls);
    }

    public function testNormalizesLeadingBackslashAndCaseAndAllowsUnloadedEventClasses(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        /** @var list<string> $called */
        $called = [];

        $provider->addListener('PhrameCms\\Optional\\UnloadedEvent', static function () use (&$called): void {
            $called[] = 'unloaded';
        });
        $provider->addListener('\\' . strtolower(ConcreteEvent::class), static function () use (&$called): void {
            $called[] = 'normalized-exact';
        }, 20);
        $provider->addListener('\\' . strtoupper(DomainEventInterface::class), static function () use (&$called): void {
            $called[] = 'normalized-interface';
        }, 10);

        $dispatcher->dispatch(new ConcreteEvent('norm'));

        self::assertSame(['normalized-exact', 'normalized-interface'], $called);
    }

    public function testCacheInvalidatesWhenNewListenersAreRegistered(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        /** @var list<string> $called */
        $called = [];

        $event = new ConcreteEvent('cache');

        // Prime empty cache
        self::assertSame([], $provider->getListenersForEvent($event));

        $provider->addListener(ConcreteEvent::class, static function () use (&$called): void {
            $called[] = 'first';
        }, 10);

        $dispatcher->dispatch($event);
        self::assertSame(['first'], $called);

        // Register a higher-priority listener after cache warm-up
        $provider->addListener(ParentEvent::class, static function () use (&$called): void {
            $called[] = 'second-higher';
        }, 20);

        $called = [];
        $dispatcher->dispatch($event);
        self::assertSame(['second-higher', 'first'], $called);
    }

    public function testListenerExceptionsPropagateUncaught(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        $provider->addListener(ConcreteEvent::class, static function (): void {
            throw new RuntimeException('Listener failure');
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Listener failure');

        $dispatcher->dispatch(new ConcreteEvent('boom'));
    }

    public function testDispatcherThrowsCoreExceptionWhenProviderYieldsNonCallable(): void
    {
        $provider = new class implements ListenerProviderInterface {
            /**
             * @return list<mixed>
             */
            public function getListenersForEvent(object $event): array
            {
                return ['not-a-callable'];
            }
        };

        $dispatcher = new EventDispatcher($provider);

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('returned a non-callable listener of type "string"');

        $dispatcher->dispatch(new ConcreteEvent('invalid'));
    }

    public function testAddListenerRejectsEmptyEventClassName(): void
    {
        $provider = new ListenerProvider();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Event class name must not be empty.');

        $provider->addListener('  \\  ', static function (): void {});
    }

    public function testListenerAddingListenerMidDispatchAppliesToSubsequentDispatches(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        /** @var list<string> $calls */
        $calls = [];

        $provider->addListener(ConcreteEvent::class, static function () use ($provider, &$calls): void {
            $calls[] = 'initial';
            $provider->addListener(ConcreteEvent::class, static function () use (&$calls): void {
                $calls[] = 'dynamic';
            }, 100);
        });

        $dispatcher->dispatch(new ConcreteEvent('first-run'));
        self::assertSame(['initial'], $calls);

        $calls = [];
        $dispatcher->dispatch(new ConcreteEvent('second-run'));
        self::assertSame(['dynamic', 'initial'], $calls);
    }
}
