<?php
namespace Opus;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Installer\PackageEvent;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginInterface;
use Composer\Plugin\Capability\CommandProvider as CommandProviderCapability;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\DependencyResolver\Operation\UpdateOperation;
use Composer\EventDispatcher\EventSubscriberInterface;

use Jfcherng\Diff\Differ;
use Jfcherng\Diff\Factory\RendererFactory;
use Jfcherng\Diff\Renderer\RendererInterface;

use RuntimeException;

/**
 * Composer processor
 *
 * @copyright iMarc, LLC
 * @author Matthew J. Sahagian [mjs] <matt@imarc.net>
 * @license MIT (See the LICENSE file at the root of this distribution)
 */
class Processor implements PluginInterface, EventSubscriberInterface, Capable
{
	/**
	 * @var string
	 */
	const NAME = 'opus';

	/**
	 * @var string
	 */
	const TAB  = '    ';

	/**
	 * How to resolve conflicts without asking, by the value of OPUS_CONFLICTS
	 */
	const POLICIES = ['overwrite', 'keep', 'fail'];

	/**
	 * Whether this run installs or updates packages.  Other commands, such as dump-autoload, leave
	 * the project alone.
	 *
	 * @var bool
	 */
	private $active = FALSE;

	/**
	 * Packages that were installed or updated in this run
	 *
	 * @var array<string, true>
	 */
	private $changed = [];

	/**
	 * @var Composer
	 */
	private $composer;

	/**
	 * How to resolve conflicts without asking, or NULL to ask
	 *
	 * @var string|null
	 */
	private $conflicts;

	/**
	 * @var RendererInterface
	 */
	private $differ;

	/**
	 * Check for external mapping
	 *
	 * @access private
	 * @var bool
	 */
	private $externalMapping = FALSE;

	/**
	 * Whether or not opus support is enabled
	 *
	 * @var boolean
	 */
	private $enabled = TRUE;

	/**
	 * The integrity level
	 *
	 * @var string
	 */
	private $integrity = 'medium';

	/**
	 * @var IOInterface
	 */
	private $interface;

	/**
	 * The framework as defined by our extra options
	 *
	 * @var string
	 */
	private $framework;

	/**
	 *  The opus map
	 *
	 * @var array<string, array<string>|array<string, string>>
	 */
	private $map = [];

	/**
	 * The map file we read/write from/to
	 *
	 * @var string
	 */
	private $mapFile;


	/**
	 * @return array<string, string|array<string, int>>
	 */
	static public function getSubscribedEvents(): array
	{
		return [
			'pre-install-cmd'        => 'start',
			'pre-update-cmd'         => 'start',
			'post-package-install'   => 'track',
			'post-package-update'    => 'track',
			'post-package-uninstall' => 'track',

			//
			// Copied classes have to be in place before Composer builds the class map.  The later
			// events cover runs with --no-autoloader.
			//

			'pre-autoload-dump'      => 'apply',
			'post-install-cmd'       => 'apply',
			'post-update-cmd'        => 'apply',
		];
	}


	/**
	 * Activate the installer
	 */
	 public function activate(Composer $composer, IOInterface $interface)
	 {
		 $this->composer  = $composer;
		 $this->interface = $interface;
		 $this->differ    = RendererFactory::make('Unified');
		 $this->mapFile   = getcwd() . DIRECTORY_SEPARATOR . self::NAME . '.map';
		 $root_package    = $this->composer->getPackage();

		 if ($config = $root_package->getExtra()[self::NAME] ?? []) {
			$options = $config['options'] ?? [];

			if (isset($config['enabled'])) {
				$this->enabled = $config['enabled'];
			}

			if (isset($options['framework'])) {
				$this->framework = $options['framework'];
			}

			if (isset($options['integrity'])) {
				$this->integrity = $options['integrity'];
			}

			if (isset($options['external-mapping'])) {
				$this->externalMapping = $options['external-mapping'];
			}

		 }

		 if (!$this->framework) {
			 $this->framework = $root_package->getName();
		 }

		 if (getenv('OPUS_DISABLED')) {
			$this->enabled = FALSE;
		 }

		$policy = getenv('OPUS_CONFLICTS');

		if ($policy) {
			if (!in_array($policy, self::POLICIES)) {
				throw new RuntimeException(sprintf(
					'Invalid OPUS_CONFLICTS "%s", use %s', $policy, implode(', ', self::POLICIES)
				));
			}

			$this->conflicts = $policy;
		}

		if ($this->enabled) {
			$this->load();
		}
	 }


	/**
	 * @return array<class-string, class-string>
	 */
	public function getCapabilities(): array
	{
		return [CommandProviderCapability::class => CommandProvider::class];
	}


	/**
	 *
	 */
	public function deactivate(Composer $composer, IOInterface $io)
	{
		//
		// Don't ever deactivate Opus
		//
	}


	/**
	 *
	 */
	public function uninstall(Composer $composer, IOInterface $io)
	{
		//
		// Don't ever uninstall Opus
		//
	}


	/**
	 * Note that this run installs or updates packages
	 */
	public function start(): void
	{
		$this->active = TRUE;
	}


	/**
	 * Remember which packages changed in this run
	 */
	public function track(PackageEvent $event): void
	{
		$operation    = $event->getOperation();
		$this->active = TRUE;

		if ($operation instanceof InstallOperation) {
			$this->changed[$operation->getPackage()->getName()] = TRUE;
		} elseif ($operation instanceof UpdateOperation) {
			$this->changed[$operation->getTargetPackage()->getName()] = TRUE;
		}
	}


	/**
	 * Bring the project files in line with the installed packages
	 *
	 * This runs once, after every package operation.  It compares the installed packages with the map
	 * instead of following single operations, so the order of operations does not matter, a package
	 * can take over the files of one it replaces, and a run that was interrupted is completed by the
	 * next one.
	 */
	public function apply(): void
	{
		if (!$this->enabled || !$this->active) {
			return;
		}

		$catalog = $this->createCatalog();

		if ($catalog->isMismatch(array_merge([], ...array_values(array_diff_key($this->map, ['__CHECKSUMS__' => TRUE]))))) {
			throw new RuntimeException(sprintf(
				'No installed package supports the framework "%s", but %s lists files of installed packages.  Check the project name or extra.opus.options.framework in composer.json',
				$this->framework,
				basename($this->mapFile)
			));
		}

		$files   = $this->compare($catalog);
		$actions = $this->decide($files);
		$report  = ['Overwrote customized' => [], 'Kept customized' => [], 'Removed' => []];
		$copied  = 0;

		foreach ($files as $path => $file) {
			$action = $actions[$path];

			if ($action == 'copy' || $action == 'overwrite') {
				$this->copy($file['source'], $path);
				$copied++;
			} elseif ($action == 'remove' && $file['current'] !== NULL) {
				$this->remove($path);
				$report['Removed'][] = $path;
			}

			if ($action == 'overwrite') {
				$report['Overwrote customized'][] = $path;
			} elseif ($action == 'keep') {
				$report['Kept customized'][] = $path;
			}

			if ($file['state'] == 'leftover') {
				unset($this->map['__CHECKSUMS__'][$path], $this->map[$path]);
			} elseif ($action && $file['new'] !== $file['recorded']) {
				$this->map['__CHECKSUMS__'][$path] = $file['new'];
			}

			if ($file['unclear'] && $action && $file['new'] !== $file['recorded']) {
				$this->interface->writeError(sprintf(
					'<warning>' . self::TAB . 'Unrelated packages ship different versions of %s, using %s</warning>',
					$path,
					$file['owner']
				));
			}
		}

		$this->updateOwners($catalog);
		$this->save();

		if ($copied) {
			$this->interface->write(sprintf(self::TAB . 'Opus copied %d file(s)', $copied));
		}

		foreach (array_filter($report) as $title => $paths) {
			$this->interface->write(self::TAB . $title . ' files:');

			foreach ($paths as $path) {
				$this->interface->write(self::TAB . '- ' . $path);
			}
		}

		$this->active  = FALSE;
		$this->changed = [];
	}


	/**
	 * Compare the project files with the installed packages, without changing anything
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function status(): array
	{
		$this->load();

		return $this->compare($this->createCatalog());
	}


	private function createCatalog(): Catalog
	{
		return new Catalog($this->composer, $this->framework, $this->externalMapping, $this->getRoot());
	}


	/**
	 * Get the state of every file that is shipped by a package or listed in the map
	 *
	 * - current:    the recorded version, unmodified
	 * - customized: the recorded version is current, but the file was modified
	 * - missing:    the recorded version is current, but the file does not exist
	 * - outdated:   the package has a version that is not recorded in the map
	 * - unmapped:   a package ships the file, but the map does not list it
	 * - leftover:   the map lists the file, but no package ships it
	 *
	 * @return array<string, array{state: string, owner: string|null, source: string, new: string|null, recorded: string, current: string|null, unclear: bool}>
	 */
	private function compare(Catalog $catalog): array
	{
		$result = [];
		$files  = $catalog->getFiles();
		$paths  = array_keys($files + array_diff_key($this->map, ['__CHECKSUMS__' => TRUE]));

		sort($paths);

		foreach ($paths as $path) {
			$local = $this->getRoot() . $path;

			foreach ($this->map[$path] ?? [] as $owner) {
				if ($catalog->isAbsent($owner)) {
					continue 2;
				}
			}

			//
			// Files without a checksum are recorded as empty
			//

			$recorded = $this->map['__CHECKSUMS__'][$path] ?? md5('');
			$current  = is_file($local) ? (md5_file($local) ?: '') : NULL;

			if (!isset($files[$path])) {
				if (!is_dir($local) && !isset($catalog->getDirectories()[$path])) {
					$result[$path] = [
						'state'    => 'leftover',
						'owner'    => $this->map[$path][0] ?? NULL,
						'source'   => '',
						'new'      => NULL,
						'recorded' => $recorded,
						'current'  => $current,
						'unclear'  => FALSE
					];
				}

				continue;
			}

			$choice = $catalog->choose($path, $recorded, $this->changed);

			if (!isset($this->map[$path])) {
				$state = 'unmapped';
			} elseif ($choice['checksum'] !== $recorded) {
				$state = 'outdated';
			} elseif ($current === NULL) {
				$state = 'missing';
			} elseif ($current !== $recorded) {
				$state = 'customized';
			} else {
				$state = 'current';
			}

			$result[$path] = [
				'state'    => $state,
				'owner'    => $choice['owner'],
				'source'   => $choice['source'],
				'new'      => $choice['checksum'],
				'recorded' => $recorded,
				'current'  => $current,
				'unclear'  => $choice['unclear']
			];
		}

		return $result;
	}


	/**
	 * Decide what to do with each file, and ask about conflicts
	 *
	 * Nothing is written before every decision is made, so stopping here leaves the project unchanged.
	 *
	 * @param array<string, array<string, mixed>> $files
	 * @return array<string, string|null> One of copy, overwrite, keep, remove, record or NULL
	 */
	private function decide(array $files): array
	{
		$actions   = [];
		$conflicts = [];

		foreach ($files as $path => $file) {
			$action   = NULL;
			$touched  = isset($this->changed[$file['owner']]);
			$local    = $this->getRoot() . $path;
			$modified = $file['current'] !== NULL && $file['current'] !== $file['recorded'];

			if ($file['state'] == 'leftover') {
				$action = $modified && $this->integrity != 'low' ? 'ask' : 'remove';

			} elseif ($file['state'] == 'missing') {
				$action = $touched ? 'copy' : NULL;

			} elseif ($file['state'] == 'customized') {
				if ($touched && $this->integrity != 'medium') {
					$action = $this->integrity == 'low' ? 'overwrite' : 'ask';
				}

			} elseif ($file['state'] != 'current') {
				if ($file['current'] === $file['new']) {
					$action = 'record';
				} elseif ($file['current'] === NULL || $this->isEquivalent($file['source'], $local)) {
					$action = 'copy';
				} elseif ($this->integrity == 'high') {
					$action = 'ask';
				} elseif (!$modified) {
					$action = 'copy';
				} else {
					$action = $this->integrity == 'low' ? 'overwrite' : 'ask';
				}
			}

			if ($action && $action != 'record') {
				$this->checkWritable($path);
			}

			if ($action == 'ask') {
				$conflicts[$path] = $file;
			}

			$actions[$path] = $action;
		}

		return array_replace($actions, $this->resolve($conflicts));
	}


	/**
	 * Resolve conflicts by policy, or by asking
	 *
	 * @param array<string, array<string, mixed>> $conflicts
	 * @return array<string, string> One of overwrite, remove or keep, keyed by path
	 */
	private function resolve(array $conflicts): array
	{
		$actions = [];
		$all     = [];

		if ($conflicts && $this->conflicts == 'fail') {
			throw new RuntimeException(sprintf(
				"Opus found conflicts and changed no project files:\n%s\nRun Composer again with OPUS_CONFLICTS=keep or OPUS_CONFLICTS=overwrite",
				implode("\n", array_map(function (string $path): string {
					return '- ' . $path;
				}, array_keys($conflicts)))
			));
		}

		if ($conflicts && !$this->conflicts && $this->interface->isInteractive()) {
			$this->interface->write(PHP_EOL . self::TAB . 'The following conflicts were found:' . PHP_EOL);
		}

		foreach ($conflicts as $path => $file) {
			$change = $file['state'] == 'leftover' ? 'remove' : 'overwrite';

			if ($this->conflicts) {
				$actions[$path] = $this->conflicts == 'keep' ? 'keep' : $change;
			} elseif (!$this->interface->isInteractive()) {
				$actions[$path] = $change == 'remove' ? 'keep' : $change;
			} else {
				$answer         = $all[$change] ?? $this->ask($path, $file, $change);
				$actions[$path] = $answer[0] == 'k' ? 'keep' : $change;

				if (strlen($answer) > 1) {
					$all[$change] = $answer;
				}
			}
		}

		return $actions;
	}


	/**
	 * Ask how to resolve a conflict
	 *
	 * @param array<string, mixed> $file
	 * @param string $change What happens if the file is not kept, either overwrite or remove
	 * @return string The first letter of the change or k, followed by a if it applies to all
	 */
	private function ask(string $path, array $file, string $change): string
	{
		$letter = $change[0];

		if ($change == 'remove') {
			$default = 'k';
			$prompt  = sprintf(
				'- %s (no longer shipped%s) [k=keep (default), r=remove, ka/ra=same for all]: ',
				$path,
				$file['owner'] ? ' by ' . $file['owner'] : ''
			);
		} else {
			$default = 'o';
			$prompt  = sprintf(
				'- %s (%s) [o=overwrite (default), k=keep, d=diff, oa/ka=same for all]: ', $path, $file['owner']
			);
		}

		while (TRUE) {
			$answer = strtolower(trim((string) $this->interface->ask(self::TAB . $prompt, $default)));

			if (in_array($answer, [$letter, 'k', $letter . 'a', 'ka'])) {
				return $answer;
			}

			if ($answer == 'keep' || $answer == $change) {
				return $answer[0];
			}

			if (in_array($answer, ['d', 'diff']) && $change == 'overwrite') {
				$this->interface->write(PHP_EOL . $this->diff($file['source'], $this->getRoot() . $path) . PHP_EOL);
			}
		}
	}


	/**
	 * Copy a source file into the project
	 */
	private function copy(string $source, string $path): void
	{
		$missing   = [];
		$directory = dirname($this->getRoot() . $path);

		while (!is_dir($directory)) {
			$missing[] = $directory;
			$directory = dirname($directory);
		}

		foreach (array_reverse($missing) as $directory) {
			if (!mkdir($directory)) {
				throw new RuntimeException(sprintf(
					'Cannot install, failure while creating requisite directory "%s"', $directory
				));
			}

			$this->map[substr($directory, strlen($this->getRoot()))] = [];
		}

		if (!copy($source, $this->getRoot() . $path)) {
			throw new RuntimeException(sprintf('Cannot install, failure while writing "%s"', $path));
		}
	}


	/**
	 * Remove a file from the project
	 */
	private function remove(string $path): void
	{
		if (!@unlink($this->getRoot() . $path)) {
			$this->interface->writeError(sprintf(
				'<warning>' . self::TAB . 'Unable to remove unused file %s; remove manually</warning>', $path
			));
		}
	}


	/**
	 * Check that a file can be written, and that nothing else is in its place
	 */
	private function checkWritable(string $path): void
	{
		$local = $this->getRoot() . $path;

		if (is_dir($local)) {
			throw new RuntimeException(sprintf('Cannot install file "%s", it is a directory', $path));
		}

		if (file_exists($local) && !is_writable($local)) {
			throw new RuntimeException(sprintf('Cannot install, cannot write to file at "%s"', $local));
		}

		do {
			$local = dirname($local);
		} while (!file_exists($local));

		if (!is_dir($local) || !is_writable($local)) {
			throw new RuntimeException(sprintf(
				'Cannot install, "%s" is not a writable directory', $local
			));
		}
	}


	/**
	 * Check whether two files differ in whitespace only
	 */
	private function isEquivalent(string $a, string $b): bool
	{
		return preg_replace('/\s/', '', file_get_contents($a) ?: '') === preg_replace('/\s/', '', file_get_contents($b) ?: '');
	}


	/**
	 * Update the owners in the map, and remove directories that Opus created and nothing uses
	 */
	private function updateOwners(Catalog $catalog): void
	{
		$shipped = $catalog->getFiles() + $catalog->getDirectories();
		$below   = [];

		foreach ($catalog->getFiles() as $path => $owners) {
			for ($parent = $path; $parent !== ''; ) {
				$parent         = substr($parent, 0, (int) strrpos($parent, '/'));
				$below[$parent] = array_merge($below[$parent] ?? [], $owners);
			}
		}

		krsort($this->map);

		foreach (array_keys($shipped + $this->map) as $path) {
			if ($path == '__CHECKSUMS__') {
				continue;
			}

			$local   = $this->getRoot() . $path;
			$current = $this->map[$path] ?? [];
			$owners  = $shipped[$path] ?? NULL;

			//
			// A directory that no package maps itself stays with the packages that use it
			//

			if ($owners === NULL) {
				$owners = array_intersect($current, $below[$path] ?? []) ?: $below[$path] ?? [];
			}

			$owners = array_merge($owners, array_filter($current, [$catalog, 'isAbsent']));

			$this->map[$path] = array_values(array_unique($owners));

			if (!$owners && (!is_dir($local) || (count(scandir($local) ?: []) == 2 && @rmdir($local)))) {
				unset($this->map[$path]);
			}
		}
	}


	private function getRoot(): string
	{
		return dirname($this->mapFile);
	}


	/**
	 * Get the difference between two files
	 *
	 * @return string The unified diff between the two
	 */
	private function diff(string $a, string $b)
	{
		$a_code = file($a, FILE_IGNORE_NEW_LINES) ?: [];
		$b_code = file($b, FILE_IGNORE_NEW_LINES) ?: [];
		$diff   = new Differ($b_code, $a_code, [
			'ignoreWhitespace' => TRUE,
			'ignoreNewLines'   => TRUE
		]);

		return $this->differ->render($diff);
	}



	/**
	 * Load the map from the map file
	 */
	private function load(): void
	{
		if (!file_exists($this->mapFile)) {
			return;
		}

		$map = json_decode(file_get_contents($this->mapFile) ?: '', TRUE);

		if (!is_array($map)) {
			throw new RuntimeException(sprintf('Broken map file at %s', $this->mapFile));
		}

		$this->map = $map;
	}


	/**
	 * Sort the map and save it to the map file
	 */
	private function save(): void
	{
		if (!$this->map && !file_exists($this->mapFile)) {
			return;
		}

		foreach ($this->map as $path => $packages) {
			if ($path == '__CHECKSUMS__') {
				ksort($this->map[$path]);
			} else {
				sort($this->map[$path]);
			}
		}

		ksort($this->map);

		if (file_put_contents($this->mapFile, json_encode($this->map)) === FALSE) {
			throw new RuntimeException(sprintf('Cannot write map file at %s', $this->mapFile));
		}
	}
}
