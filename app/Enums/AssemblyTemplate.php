<?php

namespace App\Enums;

/** A ready agenda a meeting can start from. */
enum AssemblyTemplate: string
{
    /** The election of the board (the manager), the control board, the cashier and the repair-fund contribution: what the municipality asks the protocol for (ЗУЕС чл. 47е). */
    case BoardElection = 'board_election';

    public function label(): string
    {
        return __('enums.assembly_template.'.$this->value);
    }
}
