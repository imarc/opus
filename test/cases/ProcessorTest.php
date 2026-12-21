<?php

use Opus\Test\Project;
use PHPUnit\Framework\TestCase;

/**
 * Runs Opus through Composer and checks the resulting project files and map
 */
final class ProcessorTest extends TestCase
{
	/**
	 * @var Project
	 */
	private $project;


	public function setUp(): void
	{
		$this->project = new Project();
	}


	public function tearDown(): void
	{
		$this->project->destroy();
	}


	public function testInstallCopiesAndMapsFiles(): void
	{
		$this->install(['config/a' => 'a1', 'config/sub/b' => 'b1']);

		$map = $this->project->map();

		$this->assertSame('b1', $this->project->read('config/sub/b'));
		$this->assertSame(['test/a'], $map['/config/a']);
		$this->assertSame(md5('a1'), $map['__CHECKSUMS__']['/config/a']);
	}


	public function testInstallWithoutChangesKeepsMap(): void
	{
		$this->install(['config/a' => 'a1']);

		$map = $this->project->read('opus.map');

		$this->composer(['install']);
		$this->assertSame($map, $this->project->read('opus.map'));
	}


	public function testUpdateRefreshesUnmodifiedFile(): void
	{
		$this->install(['config/a' => 'a1']);
		$this->update(['config/a' => 'a2']);

		$this->assertSame('a2', $this->project->read('config/a'));
	}


	public function testUpdateRemovesFilesNoLongerShipped(): void
	{
		$this->install(['config/a' => 'a1', 'config/b' => 'b1', 'config/sub/c' => 'c1']);
		$this->update(['config/a' => 'a1']);

		$map = $this->project->map();

		$this->assertFileDoesNotExist($this->project->path('config/b'));
		$this->assertDirectoryDoesNotExist($this->project->path('config/sub'));
		$this->assertSame(['/config', '/config/a', '__CHECKSUMS__'], array_keys($map));
		$this->assertSame(['/config/a'], array_keys($map['__CHECKSUMS__']));
	}


	public function testUpdateKeepsCustomizedFileWhenPackageFileIsUnchanged(): void
	{
		$this->install(['config/a' => 'a1']);
		$this->project->write('config/a', 'mine');
		$this->update(['config/a' => 'a1', 'config/b' => 'b1']);

		$this->assertSame('mine', $this->project->read('config/a'));
		$this->assertStringNotContainsString('conflicts were found', $this->project->output);
	}


	/**
	 * @dataProvider answers
	 */
	public function testConflictPrompt(?string $input, string $expected): void
	{
		$this->install(['config/a' => 'a1']);
		$this->project->write('config/a', 'mine');
		$this->update(['config/a' => 'a2'], $input);

		$this->assertStringContainsString('conflicts were found', $this->project->output);
		$this->assertSame($expected, $this->project->read('config/a'));
		$this->assertSame(md5('a2'), $this->project->map()['__CHECKSUMS__']['/config/a']);
	}


	/**
	 * @return array<string, array{?string, string}>
	 */
	public function answers(): array
	{
		return [
			'keep'           => ["k\n", 'mine'],
			'overwrite'      => ["o\n", 'a2'],
			'diff then keep' => ["d\nk\n", 'mine'],
			'no interaction' => [NULL, 'a2']
		];
	}


	public function testUninstallRemovesFiles(): void
	{
		$this->install(['config/a' => 'a1']);
		$this->project->remove('a');
		$this->composer(['update']);

		$this->assertDirectoryDoesNotExist($this->project->path('config'));
		$this->assertSame(['__CHECKSUMS__' => []], $this->project->map());
	}


	public function testReplacementTakesOverCustomizedFiles(): void
	{
		$this->install(['config/a' => 'a1']);
		$this->project->write('config/a', 'mine');
		$this->project->remove('a');
		$this->project->package('b', '1.0', ['config/a' => 'a1'], ['config' => 'config'], [], [
			'replace' => ['test/a' => '1.0']
		]);
		$this->composer(['update']);

		$this->assertSame('mine', $this->project->read('config/a'));
		$this->assertSame(['test/b'], $this->project->map()['/config/a']);
		$this->assertStringNotContainsString('conflicts were found', $this->project->output);
	}


	public function testSharedSourceUpdatesEveryDestination(): void
	{
		foreach (['1.0' => 's1', '2.0' => 's2'] as $version => $content) {
			$this->project->package(
				'a',
				$version,
				['.agents/skills/s' => $content, '.claude/x' => 'x'],
				['.agents' => '', '.claude' => ''],
				['.claude/skills' => '../.agents/skills']
			);
			$this->composer(['update']);

			foreach (['.agents/skills/s', '.claude/skills/s'] as $file) {
				$this->assertSame($content, $this->project->read($file));
				$this->assertSame(md5($content), $this->project->map()['__CHECKSUMS__']['/' . $file]);
			}
		}

		$this->assertFalse(is_link($this->project->path('.claude/skills')));
	}


	public function testDisabledLeavesMapAndFilesAlone(): void
	{
		$this->install(['config/a' => 'a1']);

		$map = json_encode(['/keep' => []] + $this->project->map());

		$this->project->write('opus.map', $map);
		$this->project->write('keep', 'x');
		$this->composer(['dump-autoload'], ['OPUS_DISABLED' => '1']);

		$this->assertSame($map, $this->project->read('opus.map'));
		$this->assertSame('x', $this->project->read('keep'));
	}


	public function testMapIsSavedWithoutAutoloadDump(): void
	{
		$this->install(['config/a' => 'a1', 'config/b' => 'b1']);
		$this->project->package('a', '2.0', ['config/a' => 'a2'], ['config' => 'config']);
		$this->composer(['update', '--no-autoloader']);

		$this->assertSame(md5('a2'), $this->project->map()['__CHECKSUMS__']['/config/a']);

		$this->composer(['install']);

		$this->assertFileDoesNotExist($this->project->path('config/b'));
	}


	public function testBrokenMapStopsComposer(): void
	{
		$this->install(['config/a' => 'a1']);
		$this->project->write('opus.map', '<<<<<<< HEAD');
		$this->project->package('a', '2.0', ['config/a' => 'a2'], ['config' => 'config']);

		$this->assertNotSame(0, $this->project->composer(['update']));
		$this->assertStringContainsString('Broken map file', $this->project->output);
		$this->assertSame('<<<<<<< HEAD', $this->project->read('opus.map'));
	}


	public function testNoMapWithoutOpusPackages(): void
	{
		$this->composer(['update']);

		$this->assertNull($this->project->read('opus.map'));
	}


	public function testDestinationSlashes(): void
	{
		$this->project->package(
			'a',
			'1.0',
			['js/x.js' => 'x', 'config/a' => 'a1'],
			['js/x.js' => 'public/lib/', 'config' => '/config']
		);
		$this->composer(['update']);

		$this->assertSame('x', $this->project->read('public/lib/x.js'));
		$this->assertArrayHasKey('/config/a', $this->project->map());
	}


	public function testMetapackageInProject(): void
	{
		$this->project->package('meta', '1.0', [], [], [], ['type' => 'metapackage']);
		$this->install(['config/a' => 'a1']);

		$this->assertSame('a1', $this->project->read('config/a'));
	}


	public function testRefusesSourceOutsidePackage(): void
	{
		$this->project->write('secret', 's');
		$this->project->package('a', '1.0', ['config/a' => 'a1'], ['config' => 'config'], [
			'config/s' => $this->project->path('secret')
		]);

		$this->assertNotSame(0, $this->project->composer(['update']));
		$this->assertStringContainsString('is outside the package', $this->project->output);
		$this->assertNull($this->project->read('config/s'));
	}


	public function testRefusesDestinationOutsideProject(): void
	{
		$this->project->package('a', '1.0', ['config/a' => 'a1'], ['config' => '../out']);

		$this->assertNotSame(0, $this->project->composer(['update']));
		$this->assertStringContainsString('is outside the project', $this->project->output);
		$this->assertDirectoryDoesNotExist($this->project->path('../out'));
	}


	/**
	 * @param array<string, string> $files
	 */
	private function install(array $files): void
	{
		$this->project->package('a', '1.0', $files, ['config' => 'config']);
		$this->composer(['update']);
	}


	/**
	 * @param array<string, string> $files
	 */
	private function update(array $files, ?string $input = NULL): void
	{
		$this->project->package('a', '2.0', $files, ['config' => 'config']);
		$this->composer(['update'], [], $input);
	}


	/**
	 * Run Composer and require it to succeed
	 *
	 * @param array<string> $arguments
	 * @param array<string, string> $env
	 */
	private function composer(array $arguments, array $env = [], ?string $input = NULL): void
	{
		$this->assertSame(0, $this->project->composer($arguments, $env, $input), $this->project->output);
	}
}
