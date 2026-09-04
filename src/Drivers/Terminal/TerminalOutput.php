<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Terminal;

use Symfony\Component\Console\Output\OutputInterface;

class TerminalOutput
{
    public function __construct(protected OutputInterface $output) {}

    public function write(string $text): void
    {
        $this->output->writeln($text);
    }
}
