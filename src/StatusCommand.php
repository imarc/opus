<?php
namespace Opus;

use Composer\Command\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reports how the project files differ from the installed packages, without changing anything
 */
class StatusCommand extends BaseCommand
{
	/**
	 * What each state means.  States marked as a problem set the exit status.
	 */
	const STATES = [
		'outdated'   => ['the package has a version that was never applied', TRUE],
		'unmapped'   => ['a package ships it, but opus.map does not list it', TRUE],
		'leftover'   => ['no package ships it anymore', TRUE],
		'customized' => ['changed in this project', FALSE],
		'missing'    => ['deleted from this project', FALSE]
	];

	/**
	 * @var Processor
	 */
	private $processor;


	public function __construct(Processor $processor)
	{
		$this->processor = $processor;

		parent::__construct();
	}


	protected function configure(): void
	{
		$this
			->setName('opus:status')
			->setDescription('Shows how the project files differ from the packages that Opus copied them from')
			->addOption('json', NULL, InputOption::VALUE_NONE, 'Print the result as JSON')
			->setHelp('Exits with 1 if any file is outdated, unmapped or leftover.  Customized and missing files are not problems.');
	}


	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$status = array_fill_keys(array_keys(self::STATES), []);
		$exit   = 0;

		foreach ($this->processor->status() as $path => $file) {
			if ($file['state'] == 'leftover' && $file['current'] === NULL) {
				continue;
			}

			if (isset($status[$file['state']])) {
				$status[$file['state']][] = ['path' => $path, 'package' => $file['owner']];
				$exit = self::STATES[$file['state']][1] ? 1 : $exit;
			}
		}

		if ($input->getOption('json')) {
			$output->writeln(json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '', OutputInterface::OUTPUT_RAW);

			return $exit;
		}

		foreach (array_filter($status) as $state => $files) {
			$output->writeln(sprintf('%s (%d): %s', ucfirst($state), count($files), self::STATES[$state][0]));

			foreach ($files as $file) {
				$output->writeln(sprintf('    %s%s', $file['path'], $file['package'] ? ' [' . $file['package'] . ']' : ''), OutputInterface::OUTPUT_RAW);
			}
		}

		if (!array_filter($status)) {
			$output->writeln('All files match their packages.');
		}

		return $exit;
	}
}
