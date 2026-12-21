<?php

namespace Opus\Test;

use Composer\InstalledVersions;
use RuntimeException;

/**
 * A throwaway project that installs this checkout of Opus with a real Composer process
 *
 * Every package comes from a local path repository, so the tests need no network.
 */
final class Project
{
	const FRAMEWORK = 'test/app';

	/**
	 * @var string
	 */
	public $name = self::FRAMEWORK;

	/**
	 * Composer's combined output from the last run, with line wrapping removed
	 *
	 * @var string
	 */
	public $output = '';

	/**
	 * @var array<string, string>
	 */
	private $require = ['imarc/opus' => '*'];

	/**
	 * @var array<string, string>
	 */
	private $requireDev = [];

	/**
	 * @var string
	 */
	private $root;


	public function __construct()
	{
		$this->root = realpath(sys_get_temp_dir()) . '/opus-test-' . bin2hex(random_bytes(6));

		mkdir($this->root . '/site', 0777, TRUE);
		mkdir($this->root . '/packages');
	}


	/**
	 * Create or replace a package and require it
	 *
	 * @param array<string, string> $files Contents keyed by path
	 * @param array<string, string> $map The Opus source to destination map
	 * @param array<string, string> $links Symlink targets keyed by path
	 * @param array<string, mixed> $config Additional composer.json keys
	 * @param bool $dev Whether to require it for development only
	 */
	public function package(string $name, string $version, array $files, array $map, array $links = [], array $config = [], bool $dev = FALSE): void
	{
		$path = $this->packagePath($name);

		$this->delete($path);
		mkdir($path);

		foreach ($files as $file => $content) {
			$this->put($path . '/' . $file, $content);
		}

		foreach ($links as $link => $target) {
			@mkdir(dirname($path . '/' . $link), 0777, TRUE);
			symlink($target, $path . '/' . $link);
		}

		$this->put($path . '/composer.json', json_encode($config + [
			'name'    => 'test/' . $name,
			'type'    => 'opus-package',
			'version' => $version,
			'extra'   => ['opus' => [self::FRAMEWORK => $map]]
		]));

		if ($dev) {
			$this->requireDev['test/' . $name] = '*';
		} else {
			$this->require['test/' . $name] = '*';
		}
	}


	/**
	 * Stop requiring a package
	 */
	public function remove(string $name): void
	{
		unset($this->require['test/' . $name]);
	}


	/**
	 * Run Composer in the project
	 *
	 * @param array<string> $arguments
	 * @param array<string, string> $env
	 * @param string|null $input Answers to prompts, or NULL to run without interaction
	 * @return int The exit status
	 */
	public function composer(array $arguments, array $env = [], ?string $input = NULL): int
	{
		$checkout = dirname(__DIR__, 2);
		$versions = array_filter(array_map(
			[InstalledVersions::class, 'getPrettyVersion'],
			array_combine($names = InstalledVersions::getInstalledPackages(), $names)
		));

		$path = function (string $url) use ($versions): array {
			return ['type' => 'path', 'url' => $url, 'options' => ['symlink' => TRUE, 'versions' => $versions]];
		};

		$this->write('composer.json', json_encode([
			'name'              => $this->name,
			'version'           => '1.0.0',
			'minimum-stability' => 'dev',
			'require'           => $this->require,
			'require-dev'       => (object) $this->requireDev,
			'extra'             => ['opus' => ['enabled' => TRUE]],
			'config'            => ['allow-plugins' => ['imarc/opus' => TRUE]],
			'repositories'      => [
				$path($checkout),
				$path($checkout . '/vendor/jfcherng/*'),
				$path($this->root . '/packages/*'),
				['packagist.org' => FALSE]
			]
		]));

		$command = array_merge([PHP_BINARY, $checkout . '/vendor/bin/composer'], $arguments);

		if ($input === NULL) {
			$command[] = '--no-interaction';
		}

		$process = proc_open(
			$command,
			[$input === NULL ? ['pipe', 'r'] : ['pty'], ['file', $this->root . '/output', 'w'], ['redirect', 1]],
			$pipes,
			$this->root . '/site',
			$env + ['OPUS_DISABLED' => '', 'OPUS_CONFLICTS' => '', 'COMPOSER_HOME' => $this->root . '/home'] + getenv()
		);

		if (!$process) {
			throw new RuntimeException('Cannot start Composer');
		}

		//
		// Composer only prompts on a terminal.  Closing the terminal early would hang up the process,
		// so keep it open until Composer exits.
		//

		fwrite($pipes[0], $input ?? '');

		$status       = proc_close($process);
		$this->output = preg_replace('/\s+/', ' ', file_get_contents($this->root . '/output') ?: '');

		return $status;
	}


	/**
	 * Get the contents of a project file, or NULL if it does not exist
	 */
	public function read(string $file): ?string
	{
		$path = $this->path($file);

		return is_file($path) ? file_get_contents($path) : NULL;
	}


	public function write(string $file, string $content): void
	{
		$this->put($this->path($file), $content);
	}


	public function path(string $file): string
	{
		return $this->root . '/site/' . $file;
	}


	/**
	 * @return array<string, array<mixed>>
	 */
	public function map(): array
	{
		return json_decode($this->read('opus.map') ?? '[]', TRUE);
	}


	/**
	 * Decode the JSON in the output of the last run
	 *
	 * @return array<string, array<mixed>>
	 */
	public function json(): array
	{
		return json_decode(substr($this->output, (int) strpos($this->output, '{ "')), TRUE) ?? [];
	}


	public function deleteVendor(): void
	{
		$this->delete($this->path('vendor'));
	}


	public function destroy(): void
	{
		$this->delete($this->root);
	}


	private function packagePath(string $name): string
	{
		return $this->root . '/packages/' . $name;
	}


	private function put(string $path, string $content): void
	{
		@mkdir(dirname($path), 0777, TRUE);
		file_put_contents($path, $content);
	}


	private function delete(string $path): void
	{
		if (is_link($path) || is_file($path)) {
			unlink($path);
		} elseif (is_dir($path)) {
			foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $child) {
				$this->delete($path . '/' . $child);
			}

			rmdir($path);
		}
	}
}
