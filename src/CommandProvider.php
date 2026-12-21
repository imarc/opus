<?php
namespace Opus;

use Composer\Plugin\Capability\CommandProvider as CommandProviderCapability;

/**
 * Registers the commands Opus adds to Composer
 */
class CommandProvider implements CommandProviderCapability
{
	/**
	 * @var Processor
	 */
	private $processor;


	/**
	 * @param array{plugin: Processor} $arguments
	 */
	public function __construct(array $arguments)
	{
		$this->processor = $arguments['plugin'];
	}


	public function getCommands(): array
	{
		return [new StatusCommand($this->processor)];
	}
}
