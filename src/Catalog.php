<?php
namespace Opus;

use Composer\Composer;
use Composer\Package\PackageInterface;

use RuntimeException;

/**
 * The files that the installed packages ship to the project
 *
 * Reads packages only.  It never changes the project or the map.
 */
class Catalog
{
	/**
	 * @var Composer
	 */
	private $composer;

	/**
	 * All packages below each package in the dependency tree, keyed by package name
	 *
	 * @var array<string, array<string, true>>
	 */
	private $dependencies = [];

	/**
	 * Destination directories with the names of the packages that map them
	 *
	 * @var array<string, array<string>>
	 */
	private $directories = [];

	/**
	 * @var bool
	 */
	private $externalMapping;

	/**
	 * Destination files with every package that ships them
	 *
	 * The owner is the package the source belongs to.  The mapper is the package whose
	 * configuration maps it, which differs for external mappings.
	 *
	 * @var array<string, array<array{owner: string, mapper: string, source: string}>>
	 */
	private $files = [];

	/**
	 * @var string
	 */
	private $framework;

	/**
	 * Names of all locked packages, or NULL before the first lookup
	 *
	 * @var array<string, string>|null
	 */
	private $locked;

	/**
	 * Installed packages keyed by name
	 *
	 * @var array<string, PackageInterface>
	 */
	private $packages = [];

	/**
	 * Names of installed packages, keyed by every name they provide or replace
	 *
	 * @var array<string, array<string>>
	 */
	private $providers = [];

	/**
	 * The absolute path of the project
	 *
	 * @var string
	 */
	private $root;


	public function __construct(Composer $composer, string $framework, bool $external_mapping, string $root)
	{
		$this->composer        = $composer;
		$this->framework       = $framework;
		$this->externalMapping = $external_mapping;
		$this->root            = $root;

		foreach ($composer->getRepositoryManager()->getLocalRepository()->getCanonicalPackages() as $package) {
			$this->packages[$package->getName()] = $package;

			foreach ($package->getNames() as $name) {
				$this->providers[$name][] = $package->getName();
			}
		}

		ksort($this->packages);

		foreach ($this->packages as $package) {
			foreach ($this->mappings($package) as $owner => $mapping) {
				if (isset($this->packages[$owner])) {
					$this->add($package->getName(), $owner, $mapping);
				}
			}
		}
	}


	/**
	 * Get every destination directory with the names of the packages that map it
	 *
	 * @return array<string, array<string>>
	 */
	public function getDirectories(): array
	{
		return $this->directories;
	}


	/**
	 * Get every destination file with the names of the packages that ship it
	 *
	 * @return array<string, array<string>>
	 */
	public function getFiles(): array
	{
		return array_map(function (array $candidates): array {
			return array_values(array_unique(array_column($candidates, 'owner')));
		}, $this->files);
	}


	/**
	 * Choose the package that supplies a file
	 *
	 * A package wins over the packages it depends on.  When that leaves several packages with
	 * different contents, the one that matches the recorded checksum stays, then one that changed in
	 * this run, then the first by name.
	 *
	 * @param array<string, true> $changed Packages that were installed or updated in this run
	 * @return array{owner: string, mapper: string, source: string, checksum: string, unclear: bool}
	 */
	public function choose(string $path, string $recorded, array $changed = []): array
	{
		$candidates = array_values(array_filter(
			$this->files[$path],
			function (array $candidate) use ($path): bool {
				foreach ($this->files[$path] as $other) {
					if ($this->outranks($other['mapper'], $candidate['mapper'])) {
						return FALSE;
					}
				}

				return TRUE;
			}
		));

		foreach ($candidates as $i => $candidate) {
			$candidates[$i]['checksum'] = md5_file($candidate['source']) ?: '';
		}

		$unclear = count(array_unique(array_column($candidates, 'checksum'))) > 1;

		usort($candidates, function (array $a, array $b) use ($recorded, $changed): int {
			$rank = function (array $candidate) use ($recorded, $changed): array {
				return [
					$candidate['checksum'] !== $recorded,
					!isset($changed[$candidate['owner']]),
					$candidate['owner']
				];
			};

			return $rank($a) <=> $rank($b);
		});

		return $candidates[0] + ['unclear' => $unclear];
	}


	/**
	 * Check whether a package is locked, but not installed
	 *
	 * This is the case for development packages after an installation with --no-dev.  Such a package
	 * still owns its files.
	 */
	public function isAbsent(string $name): bool
	{
		if ($this->locked === NULL) {
			$locker = $this->composer->getLocker();
			$data   = $locker->isLocked() ? $locker->getLockData() : [];

			$this->locked = array_column(array_merge($data['packages'] ?? [], $data['packages-dev'] ?? []), 'name', 'name');
		}

		return !isset($this->packages[$name]) && isset($this->locked[$name]);
	}


	/**
	 * Check whether any of the given packages is installed, although no package supports the framework
	 *
	 * This points to a wrong framework name, not to packages that stopped shipping files.
	 *
	 * @param array<string> $names
	 */
	public function isMismatch(array $names): bool
	{
		foreach ($this->packages as $package) {
			if (isset($package->getExtra()[Processor::NAME][$this->framework])) {
				return FALSE;
			}
		}

		return (bool) array_intersect($names, array_keys($this->packages));
	}


	/**
	 * Add the files of one mapping
	 *
	 * @param array<string, string> $mapping
	 */
	private function add(string $mapper, string $owner, array $mapping): void
	{
		$install_path = $this->composer->getInstallationManager()->getInstallPath($this->packages[$owner]);
		$package_root = realpath($install_path ?? '') ?: '';

		foreach ($mapping as $source => $destination) {
			$path   = trim(str_replace('\\', '/', $destination), '/');
			$is_dir = $path === '' || in_array(substr($destination, -1), ['/', '\\']);
			$source = $package_root . DIRECTORY_SEPARATOR . trim($source, '/\\');

			if (in_array('..', explode('/', $path))) {
				throw new RuntimeException(sprintf(
					'Cannot install %s, destination "%s" is outside the project', $owner, $destination
				));
			}

			$path = $path === '' ? '' : '/' . $path;

			//
			// If the destination looks like a directory, or a file is mapped to an existing directory,
			// keep the name of the source
			//

			if ($is_dir || (is_file($source) && is_dir($this->root . $path))) {
				$path .= '/' . basename(realpath($source) ?: $source);
			}

			if (is_file($source)) {
				$this->addDirectory(dirname($path), $owner);
			}

			$this->scan($package_root, $source, $path, $mapper, $owner);
		}
	}


	private function addDirectory(string $path, string $owner): void
	{
		if (trim($path, '/\\.') === '') {
			return;
		}

		if (!in_array($owner, $this->directories[$path] ?? [])) {
			$this->directories[$path][] = $owner;
		}
	}


	/**
	 * Check whether one package depends on another, but not the other way around
	 */
	private function outranks(string $a, string $b): bool
	{
		return isset($this->getDependencies($a)[$b]) && !isset($this->getDependencies($b)[$a]);
	}


	/**
	 * Get the names of all installed packages that a package depends on, directly or not
	 *
	 * @return array<string, true>
	 */
	private function getDependencies(string $name): array
	{
		if (!isset($this->dependencies[$name])) {
			$found = [];
			$queue = [$name];

			while ($queue) {
				foreach ($this->packages[array_pop($queue)]->getRequires() as $link) {
					foreach ($this->providers[$link->getTarget()] ?? [] as $dependency) {
						if (!isset($found[$dependency])) {
							$found[$dependency] = TRUE;
							$queue[]            = $dependency;
						}
					}
				}
			}

			$this->dependencies[$name] = $found;
		}

		return $this->dependencies[$name];
	}


	/**
	 * Get the source to destination maps of a package, keyed by the package they apply to
	 *
	 * This will resolve any globs for external integration packages.  An external integration
	 * package *cannot* handle installation of a package it does not depend on, so it looks
	 * through the requires to determine this.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function mappings(PackageInterface $package): array
	{
		$result       = [];
		$requirements = $package->getRequires();
		$mappings     = $package->getExtra()[Processor::NAME][$this->framework] ?? [];

		foreach ($mappings as $element => $value) {
			if (is_array($value)) {

				//
				// Check for external mapping support
				//

				if ($element != $package->getName() && !$this->externalMapping) {
					throw new RuntimeException(sprintf(
						'Cannot perform external mapping for %s, disabled', $element
					));
				}

				$pattern = implode('(.*)', array_map(function (string $part): string {
					return preg_quote($part, '#');
				}, explode('*', $element)));

				foreach ($requirements as $link) {
					if (preg_match('#^' . $pattern . '$#', $link->getTarget())) {
						$result[$link->getTarget()] = $value;
					}
				}

				$result[$element] = $value;

			} elseif (is_string($value)) {
				$result[$package->getName()][$element] = $value;

			} else {
				throw new RuntimeException(sprintf(
					'Invalid element %s of type %s', $element, gettype($value)
				));
			}
		}

		return $result;
	}


	/**
	 * Add a source file, or every file in a source directory
	 */
	private function scan(string $package_root, string $source, string $path, string $mapper, string $owner): void
	{
		$source = realpath($source) ?: '';

		if (!$source) {
			throw new RuntimeException(sprintf(
				'Cannot install, bad source entry while trying to install %s', $owner
			));
		}

		if (!str_starts_with($source . DIRECTORY_SEPARATOR, $package_root . DIRECTORY_SEPARATOR)) {
			throw new RuntimeException(sprintf(
				'Cannot install %s, source "%s" is outside the package', $owner, $source
			));
		}

		if (is_dir($source)) {
			$this->addDirectory($path, $owner);

			foreach (array_diff(scandir($source) ?: [], ['.', '..']) as $child) {
				$this->scan($package_root, $source . DIRECTORY_SEPARATOR . $child, $path . '/' . $child, $mapper, $owner);
			}

			return;
		}

		//
		// A later mapping of the same package replaces an earlier one
		//

		$candidates = array_filter($this->files[$path] ?? [], function (array $candidate) use ($mapper): bool {
			return $candidate['mapper'] !== $mapper;
		});

		$candidates[]       = compact('owner', 'mapper', 'source');
		$this->files[$path] = array_values($candidates);
	}
}
