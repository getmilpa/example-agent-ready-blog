<?php

declare(strict_types=1);

namespace Milpa\ExampleBlog\Tests\App;

use Milpa\Attributes\PluginMetadata;
use Milpa\Data\RepositoryInterface;
use Milpa\ExampleBlog\App\Kernel;
use Milpa\ExampleBlog\Blog\Post;
use Milpa\ExampleBlog\Plugins\AgentToolsPlugin\AgentToolsPlugin;
use Milpa\ExampleBlog\Plugins\BlogPlugin\BlogPlugin;
use Milpa\ExampleBlog\Plugins\StoragePlugin\StoragePlugin;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A repository is registered under the entity it stores, never under the interface every repository
 * implements. The container keeps one service per id, so `RepositoryInterface::class` as an id can
 * only ever mean one entity's rows — and nothing at the call site says whose.
 *
 * These tests ask the booted app, not its source: whoever registers the shared interface, and from
 * whichever plugin, turns them red.
 */
final class RepositoryWiringTest extends TestCase
{
    private string $file;
    private Kernel $kernel;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/posts-' . uniqid() . '.db';
        $this->kernel = Kernel::boot($this->file);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testThePostRepositoryLivesUnderItsOwnEntity(): void
    {
        $posts = $this->kernel->container()->get(Post::class . 'Repository');
        $this->assertInstanceOf(RepositoryInterface::class, $posts);

        // And it is the one the tools write to, not a second repository that happens to share a name.
        $id = $this->kernel->registry()->call('create_post', ['title' => 'T', 'body' => 'B'], ToolContext::cli())->data['id'];
        $this->assertInstanceOf(Post::class, $posts->find($id));
    }

    /** @return iterable<string, array{string}> */
    public static function sharedRepositoryTypes(): iterable
    {
        yield 'RepositoryInterface' => [RepositoryInterface::class];
        // A string, not ::class: this type arrives in later milpa/data releases than the one required here.
        yield 'AtomicRepository' => ['Milpa\Data\AtomicRepository'];
    }

    #[DataProvider('sharedRepositoryTypes')]
    public function testNoPluginRegistersATypeEveryRepositoryShares(string $type): void
    {
        foreach ([$type, '\\' . $type] as $id) {
            $this->assertFalse(
                $this->kernel->container()->has($id),
                "{$id} is registered as a service. Register the repository under its entity instead: Post::class . 'Repository'.",
            );
        }
    }

    public function testTheCapabilityGraphNamesTheSameIdTheContainerHolds(): void
    {
        $declared = [];
        foreach ($this->kernel->plugins() as $plugin) {
            $metadata = (new \ReflectionClass($plugin))->getAttributes(PluginMetadata::class)[0]->newInstance();
            $declared[$plugin::class] = ['provides' => $metadata->provides, 'requires' => $metadata->requires];
        }

        $posts = Post::class . 'Repository';
        $this->assertEquals([
            StoragePlugin::class => ['provides' => [$posts], 'requires' => []],
            BlogPlugin::class => ['provides' => [], 'requires' => [$posts]],
            AgentToolsPlugin::class => ['provides' => [], 'requires' => [$posts]],
        ], $declared);
    }
}
