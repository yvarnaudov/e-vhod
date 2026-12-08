<?php

namespace App\Domain\Assemblies;

use App\Domain\Compliance\BoardRegistration;
use App\Enums\AssemblyTemplate;
use App\Enums\DecisionType;
use App\Enums\OfficerPosition;
use App\Models\Building;
use App\Support\Money;

/**
 * The agenda a template starts with. The names and the amount are filled in from what the building already holds (the officers and the active
 * repair-fund fees), otherwise left as lines to complete — the manager edits the agenda before the invitation goes out, and the protocol carries
 * who was elected, which is what the municipality enters in the register.
 */
final class AssemblyTemplates
{
    /** @return list<array{title: string, description: ?string, decision_type: string, proposal_text: ?string}> */
    public static function agenda(AssemblyTemplate $template, Building $building): array
    {
        return match ($template) {
            AssemblyTemplate::BoardElection => self::boardElection($building),
        };
    }

    /** @return list<array{title: string, description: ?string, decision_type: string, proposal_text: ?string}> */
    private static function boardElection(Building $building): array
    {
        $registration = BoardRegistration::for($building);
        $names = fn (array $positions) => collect($registration['board'])->merge($registration['controllers'])->merge($registration['cashiers'])
            ->filter(fn ($o) => in_array($o->position, $positions, true))->map(fn ($o) => $o->person->name)->implode(', ');
        $blank = __('assemblies.templates.blank');
        $or = fn (string $name) => $name !== '' ? $name : $blank;

        $fund = $registration['repair_fund_minor'] > 0 ? Money::format($registration['repair_fund_minor']).' '.($building->tenant()->value('currency') ?? 'EUR') : $blank;
        $item = fn (string $key, string $proposal) => [
            'title' => __("assemblies.templates.board_election.$key.title"), 'description' => __("assemblies.templates.board_election.$key.description"),
            'decision_type' => DecisionType::MajorityOfPresent->value, 'proposal_text' => $proposal,
        ];

        return [
            $item('board', __('assemblies.templates.board_election.board.proposal', [
                'chairman' => $or($names([OfficerPosition::Chairman, OfficerPosition::Manager, OfficerPosition::HouseManager])), 'members' => $or($names([OfficerPosition::BoardMember])),
            ])),
            $item('controller', __('assemblies.templates.board_election.controller.proposal', ['names' => $or($names([OfficerPosition::Controller]))])),
            $item('cashier', __('assemblies.templates.board_election.cashier.proposal', ['name' => $or($names([OfficerPosition::Cashier]))])),
            $item('fund', __('assemblies.templates.board_election.fund.proposal', ['amount' => $fund])),
            $item('register', __('assemblies.templates.board_election.register.proposal')),
        ];
    }
}
