<?php

declare(strict_types=1);


use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\same;
use function GalacticShrine\Ender\Tests\Support\check;
use function GalacticShrine\Ender\Tests\Support\throws;
use function GalacticShrine\Ender\Tests\Support\sampleDir;
use function GalacticShrine\Ender\Tests\Support\withTmp;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\TestPlugin;
use GalacticShrine\Ender\Console\Application;
use GalacticShrine\Ender\Console\Command\InputCommandInterface;
use GalacticShrine\Ender\Console\Input\Input;
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\Console\Output\OutputInterface;
use GalacticShrine\Ender\Console\Output\StreamOutput;
use GalacticShrine\Ender\Contracts\Identity\IdentifierFactoryInterface;
use GalacticShrine\Ender\Contracts\Identity\IdentifierInterface;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\EventDispatcher\EventDispatcher;
use GalacticShrine\Ender\EventDispatcher\StoppableEventInterface;
use GalacticShrine\Ender\FrameworkBundle\FrameworkFactory;
use GalacticShrine\Ender\HttpFoundation\JsonResponse;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use GalacticShrine\Ender\HttpKernel\MiddlewareInterface;
use GalacticShrine\Ender\HttpKernel\RequestHandlerInterface;
use GalacticShrine\Ender\HttpKernel\Event\KernelExceptionEvent;
use GalacticShrine\Ender\HttpKernel\Event\RequestReceivedEvent;
use GalacticShrine\Ender\HttpKernel\Event\ResponseCreatedEvent;
use GalacticShrine\Ender\Messenger\EnvelopeFactory;
use GalacticShrine\Ender\Messenger\MessageBus;
use GalacticShrine\Ender\Messenger\Transport\InMemoryTransport;
use GalacticShrine\Ender\Plugin\PluginContext;
use GalacticShrine\Ender\Plugin\PluginInterface;
use GalacticShrine\Ender\Plugin\PluginManager;
use GalacticShrine\Ender\Plugin\Exception\PluginException;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\Runtime\Runtime;
use GalacticShrine\Ender\Worker\Worker;

final class MessagingAndPluginsTest extends TestCase
{
    /** Events: priority, parent/interface listeners and propagation stop */
    public function test01EventsPriorityParentInterfaceListenersAndPropagationStop(): void
    {
    $Events = new EventDispatcher();
    $Seen = [];
    $Event = new class implements StoppableEventInterface {
        private bool $Stopped = false;
        public function Stop(): void { $this->Stopped = true; }
        public function IsPropagationStopped(): bool { return $this->Stopped; }
    };
    $Events->AddListener(StoppableEventInterface::class, static function ($Value) use (&$Seen): void {
        $Seen[] = 'low';
    }, -10);
    $Events->AddListener($Event::class, static function ($Value) use (&$Seen): void {
        $Seen[] = 'high'; $Value->Stop();
    }, 10);
    same($Events->Dispatch($Event), $Event);
    same($Seen, ['high']);
    }

    /** Events: listener removal and stable registration order */
    public function test02EventsListenerRemovalAndStableRegistrationOrder(): void
    {
    $Events = new EventDispatcher();
    $Seen = [];
    $A = $Events->AddListener(stdClass::class, static function () use (&$Seen): void { $Seen[] = 1; });
    $Events->AddListener(stdClass::class, static function () use (&$Seen): void { $Seen[] = 2; });
    $Events->Dispatch(new stdClass());
    same($Seen, [1, 2]);
    check($Events->RemoveListener($A));
    check(!$Events->RemoveListener($A));
    $Events->Dispatch(new stdClass());
    same($Seen, [1, 2, 2]);
    }

    /** Plugin lifecycle: dependencies, activation, cleanup and disabling */
    public function test03PluginLifecycleDependenciesActivationCleanupAndDisabling(): void
    {
    $Events = new EventDispatcher();
    $Log = new ArrayObject();
    $Manager = new PluginManager(new Container(), $Events);
    $Manager->Register(TestPlugin('base', [], $Log));
    $Manager->Register(TestPlugin('tools', ['base'], $Log));
    $Manager->Enable('tools');
    same($Manager->Enabled(), ['base', 'tools']);
    same($Log->getArrayCopy(), ['boot:base', 'boot:tools']);
    $Events->Dispatch(new stdClass());
    same(array_slice($Log->getArrayCopy(), 2), ['event:base', 'event:tools']);
    throws(PluginException::class, static fn () => $Manager->Disable('base'));
    $Manager->DisableAll();
    same(array_slice($Log->getArrayCopy(), -2), ['stop:tools', 'stop:base']);
    $Before = count($Log);
    $Events->Dispatch(new stdClass());
    same(count($Log), $Before);
    }

    /** Plugin lifecycle: failure rolls back newly activated dependencies */
    public function test04PluginLifecycleFailureRollsBackNewlyActivatedDependencies(): void
    {
    $Events = new EventDispatcher();
    $Log = new ArrayObject();
    $Manager = new PluginManager(new Container(), $Events);
    $Manager->Register(TestPlugin('base', [], $Log));
    $Manager->Register(TestPlugin('broken', ['base'], $Log, true));
    throws(PluginException::class, static fn () => $Manager->Enable('broken'));
    same($Manager->Enabled(), []);
    same($Log->getArrayCopy(), ['boot:base', 'boot:broken', 'stop:base']);
    $Before = count($Log);
    $Events->Dispatch(new stdClass());
    same(count($Log), $Before);
    }

    /** Plugin lifecycle: cyclic and unknown dependency errors */
    public function test05PluginLifecycleCyclicAndUnknownDependencyErrors(): void
    {
    $Manager = new PluginManager(new Container(), new EventDispatcher());
    $Log = new ArrayObject();
    $Manager->Register(TestPlugin('a', ['b'], $Log));
    $Manager->Register(TestPlugin('b', ['a'], $Log));
    throws(PluginException::class, static fn () => $Manager->Enable('a'));
    same($Manager->Enabled(), []);
    throws(PluginException::class, static fn () => $Manager->Enable('missing'));
    throws(PluginException::class, static fn () => $Manager->Register(TestPlugin('a', [], $Log)));
    }

    /** Messaging: envelopes use pluggable IDs and queue acknowledges reliably */
    public function test06MessagingEnvelopesUsePluggableIDsAndQueueAcknowledgesReliably(): void
    {
    $Factory = new EnvelopeFactory(TestIds());
    $First = $Factory->Wrap((object) ['id' => 1]);
    $Second = $Factory->Wrap((object) ['id' => 2]);
    same($First->Id->GetType(), 'test');
    check($First->Id->ToStorageString() !== $Second->Id->ToStorageString());
    $Transport = new InMemoryTransport();
    $Transport->Send($First);
    $Transport->Send($Second);
    same($Transport->Count(), 2);
    same($Transport->Receive(), $First);
    $Transport->Reject($First, true);
    same($Transport->Receive(), $Second);
    $Transport->Acknowledge($Second);
    same($Transport->Receive(), $First);
    $Transport->Acknowledge($First);
    same($Transport->Count(), 0);
    throws(LogicException::class, static fn () => $Transport->Acknowledge($First));
    }

    /** Messaging: worker processes and rejects errors without leaking */
    public function test07MessagingWorkerProcessesAndRejectsErrorsWithoutLeaking(): void
    {
    $Factory = new EnvelopeFactory(TestIds());
    $Transport = new InMemoryTransport();
    $Transport->Send($Factory->Wrap(new stdClass()));
    $Transport->Send($Factory->Wrap(new DateTimeImmutable()));
    $Events = [];
    $Bus = new MessageBus();
    $Bus->Register(stdClass::class, static function () use (&$Events): void { $Events[] = 'handled'; });
    $Errors = [];
    $Worker = new Worker($Bus, static function (Throwable $Error) use (&$Errors): void { $Errors[] = $Error->getMessage(); });
    $Report = $Worker->Run($Transport, 10);
    same($Report->Processed, 1);
    same($Report->Failed, 1);
    same($Events, ['handled']);
    same(count($Errors), 1);
    same($Transport->Count(), 0);
    throws(InvalidArgumentException::class, static fn () => $Worker->Run($Transport, 0));
    }

    /** Messaging: worker respects bounded processing and stop callback */
    public function test08MessagingWorkerRespectsBoundedProcessingAndStopCallback(): void
    {
    $Factory = new EnvelopeFactory(TestIds());
    $Transport = new InMemoryTransport();
    foreach (range(1, 3) as $Num) { $Transport->Send($Factory->Wrap((object) ['n' => $Num])); }
    $Bus = new MessageBus();
    $Bus->Register(stdClass::class, static function (): void {});
    same((new Worker($Bus))->Run($Transport, 1)->Processed, 1);
    same($Transport->Count(), 2);
    same((new Worker($Bus))->Run($Transport, 10, static fn (): bool => true)->Processed, 0);
    same($Transport->Count(), 2);
    }

    /** HTTP: middleware ordering, response event and early response */
    public function test09HTTPMiddlewareOrderingResponseEventAndEarlyResponse(): void
    {
    $Router = new Router();
    $Log = [];
    $Router->Add(['GET'], '/ok', static function () use (&$Log): Response {
        $Log[] = 'handler';
        return new Response('okay');
    });
    $Dispatcher = new EventDispatcher();
    $Dispatcher->AddListener(RequestReceivedEvent::class, static function () use (&$Log): void { $Log[] = 'received'; });
    $Dispatcher->AddListener(ResponseCreatedEvent::class, static function (ResponseCreatedEvent $Event) use (&$Log): void {
        $Log[] = 'response';
        $Event->Response = $Event->Response->WithHeader('x-event', 'yes');
    });
    $Kernel = new HttpKernel($Router, Events: $Dispatcher);
    $Middleware = static function (string $Name) use (&$Log): MiddlewareInterface {
        return new class($Name, $Log) implements MiddlewareInterface {
            private array $Log;
            public function __construct(private string $Name, array &$Log) { $this->Log =& $Log; }
            public function Process(Request $Request, RequestHandlerInterface $Next): Response {
                $this->Log[] = 'before:' . $this->Name;
                $Response = $Next->Handle($Request);
                $this->Log[] = 'after:' . $this->Name;
                return $Response;
            }
        };
    };
    $Kernel->AddMiddleware($Middleware('outer'));
    $Kernel->AddMiddleware($Middleware('inner'));
    $Result = $Kernel->Handle(new Request('GET', '/ok'));
    same($Result->StatusCode, 200);
    same($Result->Header('X-EVENT'), 'yes');
    same($Log, ['received', 'before:outer', 'before:inner', 'handler', 'after:inner', 'after:outer', 'response']);
    }

    /** HTTP: HEAD, OPTIONS, 405/Allow, route generation and JSON requests */
    public function test10HTTPHEADOPTIONS405AllowRouteGenerationAndJSONRequests(): void
    {
    $Router = new Router();
    $Router->Add(['GET'], '/users/{id}', static fn (Request $Request, array $Params) => new JsonResponse($Params), 'user_show');
    same($Router->Generate('user_show', ['id' => 'name space']), '/users/name%20space');
    throws(InvalidArgumentException::class, static fn () => $Router->Generate('user_show'));
    $Kernel = new HttpKernel($Router);
    $Head = $Kernel->Handle(new Request('HEAD', '/users/abc'));
    same($Head->StatusCode, 200);
    same($Head->Content, '');
    $Options = $Kernel->Handle(new Request('OPTIONS','/users/abc'));
    same($Options->StatusCode, 204);
    check(str_contains($Options->Header('Allow') ?? '', 'HEAD'));
    $Nope = $Kernel->Handle(new Request('PATCH', '/users/abc'));
    same($Nope->StatusCode, 405);
    check(str_contains($Nope->Header('Allow') ?? '', 'GET'));
    same((new Request('POST','/', ['Content-Type' => 'application/json'], '{"a":1}'))->Json(), ['a' => 1]);
    same((new Request('GET', '/', ['Content-Type' => 'application/json']))->Header('content-type'), 'application/json');
    throws(InvalidArgumentException::class, static fn () => (new Request('POST', '/', [], '{broken'))->Json());
    throws(InvalidArgumentException::class, static fn () => (new Request('POST', '/', [], '42'))->Json());
    }

    /** HTTP: throwable errors are intercepted but never exposed by default */
    public function test11HTTPThrowableErrorsAreInterceptedButNeverExposedByDefault(): void
    {
    $Router = new Router();
    $Router->Add(['GET'], '/broken', static fn (): Response => throw new RuntimeException('secret token'));
    $Events = new EventDispatcher();
    $Errors = [];
    $Kernel = new HttpKernel($Router, static function (Throwable $Error) use (&$Errors): void {
        $Errors[] = $Error->getMessage();
    }, $Events);
    same($Kernel->Handle(new Request('GET','/broken'))->Content, 'Internal Server Error');
    same($Errors, ['secret token']);
    $Events->AddListener(KernelExceptionEvent::class, static function (KernelExceptionEvent $Event): void {
        $Event->Response = new JsonResponse(['error' => 'service_unavailable'], 503);
    });
    same($Kernel->Handle(new Request('GET','/broken'))->StatusCode, 503);
    }

    /** Console: options/flags, structured commands, help and stream output */
    public function test12ConsoleOptionsFlagsStructuredCommandsHelpAndStreamOutput(): void
    {
    $Parsed = Input::Parse(['--mode=json', '-vx', '--', '--literal', 'file.txt']);
    same($Parsed->Option('mode'), 'json');
    same($Parsed->Option('v'), true);
    same($Parsed->Option('x'), true);
    same($Parsed->Arguments, ['--literal', 'file.txt']);
    $App = new Application();
    $App->Add(new class implements InputCommandInterface {
        public function GetName(): string { return 'demo:test'; }
        public function GetDescription(): string { return 'Structured input demonstration'; }
        public function ExecuteInput(Input $Input, OutputInterface $Output): int {
            $Output->Writeln($Input->Option('name', 'none') . ':' . $Input->Argument(0, '-'));
            return 0;
        }
    });
    $Output = new BufferedOutput();
    same($App->Run(['demo:test','--name=James','hello'], $Output), 0);
    same($Output->GetStdout(), "James:hello\n");
    same($App->Run(['demo:test','--help'], $Output), 0);
    check(str_contains($Output->GetStdout(), 'Structured input'));
    $Out = fopen('php://temp', 'w+');
    $Err = fopen('php://temp', 'w+');
    check(is_resource($Out) && is_resource($Err));
    try {
        $Stream = new StreamOutput($Out, $Err);
        $Stream->Writeln('ready'); $Stream->Writeln('warning', true);
        rewind($Out); rewind($Err);
        same(stream_get_contents($Out), "ready\n");
        same(stream_get_contents($Err), "warning\n");
        // Buffered and streamed console output must share the same LF convention.
        $Comparable = new BufferedOutput();
        $Comparable->Writeln('ready');
        $Comparable->Writeln('warning', true);
        rewind($Out);
        rewind($Err);
        same(stream_get_contents($Out), $Comparable->GetStdout());
        same(stream_get_contents($Err), $Comparable->GetStderr());
    } finally { fclose($Out); fclose($Err); }
    }

    /** Runtime: boot/terminate order and cleanup on exceptions */
    public function test13RuntimeBootTerminateOrderAndCleanupOnExceptions(): void
    {
    $Runtime = new Runtime(sys_get_temp_dir());
    $Calls = [];
    $Runtime->OnBoot(static function () use (&$Calls): void { $Calls[] = 'boot'; });
    $Runtime->OnTerminate(static function () use (&$Calls): void { $Calls[] = 'first'; });
    $Runtime->OnTerminate(static function () use (&$Calls): void { $Calls[] = 'last'; });
    same($Runtime->Execute(static function (Runtime $R) use (&$Calls): int {
        $Calls[] = 'run';
        check($R->IsBooted());
        return 12;
    }, false), 12);
    same($Calls, ['boot', 'run', 'last', 'first']);
    check(!$Runtime->IsBooted());
    throws(RuntimeException::class, static fn () => $Runtime->Execute(static fn () => throw new RuntimeException('broken'), false));
    check(!$Runtime->IsBooted());
    }

    /** Standard framework binds plugin, events, messenger and GsId envelope factory */
    public function test14StandardFrameworkBindsPluginEventsMessengerAndGsIdEnvelopeFactory(): void
    {
    $Runtime = FrameworkFactory::Create(sys_get_temp_dir(), false);
    $Container = $Runtime->Services();
    check($Container->Get(EventDispatcher::class) instanceof EventDispatcher);
    check($Container->Get(PluginManager::class) instanceof PluginManager);
    check($Container->Get(MessageBus::class) instanceof MessageBus);
    check($Container->Get(Worker::class) instanceof Worker);
    check($Container->Get(EnvelopeFactory::class) instanceof EnvelopeFactory);
    $Runtime->Terminate();
    check(!$Runtime->IsBooted());
    }

    /** Component manifests do not require Symfony or Twig */
    public function test15ComponentManifestsDoNotRequireSymfonyOrTwig(): void
    {
    $Root = dirname(__DIR__);
    foreach (glob($Root . '/src/GalacticShrine/Ender/*/*/composer.json') ?: [] as $Manifest) {
        $Json = json_decode(file_get_contents($Manifest), true, flags: JSON_THROW_ON_ERROR);
        foreach (array_keys($Json['require'] ?? []) as $Dependency) {
            check(!str_starts_with($Dependency, 'symfony/'), 'Symfony dependency: ' . $Manifest);
            check($Dependency !== 'twig/twig', 'Twig dependency: ' . $Manifest);
        }
    }
    }

    /** Plugin context publishes scoped services and removes them after disable */
    public function test16PluginContextPublishesScopedServicesAndRemovesThemAfterDisable(): void
    {
    $Container = new Container();
    $Manager = new PluginManager($Container, new EventDispatcher());
    $Manager->Register(new class implements PluginInterface {
        public function GetName(): string { return 'scoped'; }
        public function GetDependencies(): array { return []; }
        public function Boot(PluginContext $Context): void {
            $Context->PublishService('scoped.service', (object) ['enabled' => true]);
        }
        public function Shutdown(PluginContext $Context): void {
            check($Context->GetService('scoped.service')->enabled);
        }
    });
    $Manager->Enable('scoped');
    check($Container->Has('scoped.service'));
    $Manager->Disable('scoped');
    check(!$Container->Has('scoped.service'));
    }

    /** In-memory queue rejects duplicate message identifiers */
    public function test17InMemoryQueueRejectsDuplicateMessageIdentifiers(): void
    {
    $Factory = new EnvelopeFactory(TestIds());
    $Envelope = $Factory->Wrap(new stdClass());
    $Queue = new InMemoryTransport();
    $Queue->Send($Envelope);
    throws(LogicException::class, static fn () => $Queue->Send($Envelope));
    $Queue->Acknowledge($Queue->Receive());
    throws(LogicException::class, static fn () => $Queue->Send($Envelope));
    }

    /** Explicit HEAD route takes precedence over implicit GET fallback */
    public function test18ExplicitHEADRouteTakesPrecedenceOverImplicitGETFallback(): void
    {
    $Router = new Router();
    $Called = [];
    $Router->Add(['GET'], '/resource', static function () use (&$Called): Response {
        $Called[] = 'get'; return new Response('get');
    });
    $Router->Add(['HEAD'], '/resource', static function () use (&$Called): Response {
        $Called[] = 'head'; return new Response('head');
    });
    $Response = (new HttpKernel($Router))->Handle(new Request('HEAD', '/resource'));
    same($Response->Content, '');
    same($Called, ['head']);
    }

    /** Runtime termination runs every cleanup even if one fails */
    public function test19RuntimeTerminationRunsEveryCleanupEvenIfOneFails(): void
    {
    $Runtime = new Runtime(sys_get_temp_dir());
    $Log = [];
    $Runtime->OnTerminate(static function () use (&$Log): void { $Log[] = 'second'; });
    $Runtime->OnTerminate(static function () use (&$Log): void {
        $Log[] = 'first'; throw new RuntimeException('cleanup error');
    });
    $Runtime->Boot(false);
    throws(RuntimeException::class, static fn () => $Runtime->Terminate());
    same($Log, ['first', 'second']);
    check(!$Runtime->IsBooted());
    }

    /** CLI and HTTP messages can be translated without coupling to TextManager */
    public function test20CLIAndHTTPMessagesCanBeTranslatedWithoutCouplingToTextManager(): void
    {
    $Texts = new \GalacticShrine\Ender\TextManager\TextManager('en');
    $Src = dirname(__DIR__) . '/src/GalacticShrine/Ender/Component/';
    $Texts->loadFile($Src . 'Console/resources/console.fr.json');
    $Texts->loadFile($Src . 'HttpKernel/resources/http.fr.json');
    $App = new Application(Translator: $Texts, Locale: 'fr');
    $Output = new BufferedOutput();
    same($App->Run(['missing:command'], $Output), 1);
    check(str_contains($Output->GetStderr(), 'Commande inconnue'));
    $Kernel = new HttpKernel(new Router(), Translator: $Texts, Locale: 'fr');
    same($Kernel->Handle(new Request('GET', '/missing'))->Content, 'Ressource introuvable');
    }

}
