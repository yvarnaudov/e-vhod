<?php

namespace Tests\Unit;

use App\Domain\Assemblies\QuorumCalculator;
use App\Domain\Assemblies\TallyResult;
use App\Domain\Assemblies\VotingTally;
use App\Enums\DecisionType;
use PHPUnit\Framework\TestCase;

class AssemblyMathTest extends TestCase
{
    private const TOTAL = 100_000_000; // 100.000000 идеални части

    private function micro(float $parts): int
    {
        return (int) round($parts * 1_000_000);
    }

    public function test_the_quorum_is_at_least_51_percent(): void
    {
        $q = new QuorumCalculator;

        $this->assertFalse($q->evaluate($this->micro(49.5), self::TOTAL, 5100)->reached);
        $this->assertFalse($q->evaluate($this->micro(50), self::TOTAL, 5100)->reached);
        $this->assertFalse($q->evaluate($this->micro(50.999999), self::TOTAL, 5100)->reached);
        $this->assertTrue($q->evaluate($this->micro(51), self::TOTAL, 5100)->reached);          // "най-малко 51 на сто": exactly 51 is enough
        $this->assertTrue($q->evaluate($this->micro(100), self::TOTAL, 5100)->reached);
        $this->assertSame(49.5, $q->evaluate($this->micro(49.5), self::TOTAL, 5100)->percent());

        // the repeat session an hour later: not less than 26%
        $this->assertFalse($q->evaluate($this->micro(25.9), self::TOTAL, 2600)->reached);
        $this->assertTrue($q->evaluate($this->micro(26), self::TOTAL, 2600)->reached);
    }

    public function test_the_session_of_the_next_day_has_no_quorum_requirement(): void
    {
        $q = new QuorumCalculator;

        $this->assertTrue($q->evaluate(0, self::TOTAL, 0)->reached);
        $this->assertTrue($q->evaluate($this->micro(3), self::TOTAL, 0)->reached);
    }

    public function test_quorum_threshold_is_configurable_and_empty_buildings_never_reach_it(): void
    {
        $q = new QuorumCalculator;

        $this->assertFalse($q->evaluate($this->micro(60), self::TOTAL, 6667)->reached);
        $this->assertTrue($q->evaluate($this->micro(67), self::TOTAL, 6667)->reached);
        $this->assertFalse($q->evaluate(0, 0, 5100)->reached);
        $this->assertSame(0.0, $q->evaluate(0, 0, 5100)->percent());
    }

    private function tally(DecisionType $type, float $for, float $against, float $abstain, float $present, int $majorityBp = 5000): TallyResult
    {
        return (new VotingTally)->evaluate($type, $this->micro($for), $this->micro($against), $this->micro($abstain), $this->micro($present), self::TOTAL, $majorityBp);
    }

    public function test_majority_of_all_is_measured_against_the_whole_building(): void
    {
        // 60 present, all voted. 51 for is more than half of ALL parts -> adopted.
        $this->assertSame('adopted', $this->tally(DecisionType::MajorityOfAll, 51, 9, 0, 60)->status);
        // 40 of 60 present vote for: a large majority of those present, but not of all parts -> rejected once everybody voted.
        $this->assertSame('rejected', $this->tally(DecisionType::MajorityOfAll, 40, 20, 0, 60)->status);
        // exactly 50% is not more than 50%
        $this->assertSame('rejected', $this->tally(DecisionType::MajorityOfAll, 50, 10, 0, 60)->status);
    }

    public function test_items_stay_pending_while_missing_votes_could_still_decide_them(): void
    {
        // 70 present; 30 voted for, 10 against, 30 still to vote: could reach 60 > 50 -> pending.
        $pending = $this->tally(DecisionType::MajorityOfAll, 30, 10, 0, 70);
        $this->assertSame('pending', $pending->status);

        // 70 present; 5 for, 40 against, 25 to vote: at most 30 for -> already impossible -> rejected early.
        $this->assertSame('rejected', $this->tally(DecisionType::MajorityOfAll, 5, 40, 0, 70)->status);
    }

    public function test_two_thirds_and_unanimity(): void
    {
        $this->assertSame('adopted', (new VotingTally)->evaluate(DecisionType::TwoThirdsOfAll, 66_666_667, 0, 0, 80_000_000, self::TOTAL)->status);   // ≥ 2/3
        $this->assertSame('rejected', (new VotingTally)->evaluate(DecisionType::TwoThirdsOfAll, 66_666_666, 13_333_334, 0, 80_000_000, self::TOTAL)->status);
        $this->assertSame('rejected', $this->tally(DecisionType::TwoThirdsOfAll, 60, 10, 0, 70)->status);

        $this->assertSame('adopted', $this->tally(DecisionType::Unanimous, 100, 0, 0, 100)->status);
        $this->assertSame('rejected', $this->tally(DecisionType::Unanimous, 99, 0, 1, 100)->status);       // one abstention: not unanimous
        $this->assertSame('rejected', $this->tally(DecisionType::Unanimous, 70, 0, 0, 70)->status);        // absent owners can never make it unanimous
    }

    public function test_majority_of_present_is_measured_against_the_present_parts(): void
    {
        $r = $this->tally(DecisionType::MajorityOfPresent, 20, 10, 0, 30);

        $this->assertSame('adopted', $r->status);
        $this->assertSame(66.7, round($r->forPct(), 1));            // percentages are relative to the base (present parts)
        $this->assertSame('rejected', $this->tally(DecisionType::MajorityOfPresent, 15, 15, 0, 30)->status);
        $this->assertSame('rejected', $this->tally(DecisionType::MajorityOfPresent, 0, 0, 0, 0)->status);  // nobody present
    }

    public function test_the_majority_threshold_is_configurable(): void
    {
        $this->assertSame('rejected', $this->tally(DecisionType::MajorityOfAll, 60, 0, 0, 60, majorityBp: 6667)->status);
        $this->assertSame('adopted', $this->tally(DecisionType::MajorityOfAll, 67, 0, 0, 67, majorityBp: 6667)->status);
    }

    public function test_fifty_one_percent_and_three_quarters_of_all(): void
    {
        $this->assertSame('adopted', $this->tally(DecisionType::FiftyOneOfAll, 51, 9, 0, 60)->status);       // "не по-малко от 51 на сто": exactly 51 is enough
        $this->assertSame('rejected', $this->tally(DecisionType::FiftyOneOfAll, 50.9, 9.1, 0, 60)->status);
        $this->assertSame('rejected', $this->tally(DecisionType::FiftyOneOfAll, 40, 20, 0, 60)->status);     // a majority of those present is not enough

        $this->assertSame('adopted', $this->tally(DecisionType::ThreeQuartersOfAll, 75, 0, 0, 80)->status);
        $this->assertSame('rejected', $this->tally(DecisionType::ThreeQuartersOfAll, 74.9, 5.1, 0, 80)->status);
        $this->assertSame('pending', $this->tally(DecisionType::ThreeQuartersOfAll, 60, 0, 0, 90)->status);  // 30 present still to vote: 90 could be reached
    }

    public function test_a_decision_can_also_need_more_than_half_of_the_objects(): void
    {
        $tally = new VotingTally;
        $of = fn (int $forUnits, int $total, int $remaining = 0, float $for = 70) => $tally->evaluate(DecisionType::MajorityOfPresent, $this->micro($for), 0, 0, $this->micro(70), self::TOTAL, 5000, $forUnits, $total, $remaining);

        $this->assertSame('adopted', $of(3, 5)->status);
        $this->assertSame('rejected', $of(2, 4)->status);       // exactly half of the objects is not "more than half"
        $this->assertSame('pending', $of(2, 4, 1)->status);     // one object present has not voted yet and could decide it
        $this->assertSame(2, $of(2, 4, 1)->forUnits);
        $this->assertSame(4, $of(2, 4, 1)->totalUnits);
        $this->assertNull($tally->evaluate(DecisionType::MajorityOfPresent, 1, 0, 0, 1, 1)->totalUnits);          // not asked for: nothing counted
    }

    public function test_informational_items_need_no_vote(): void
    {
        $this->assertSame('adopted', $this->tally(DecisionType::Informational, 0, 0, 0, 10)->status);
    }

    public function test_percentages_of_each_choice(): void
    {
        $r = $this->tally(DecisionType::MajorityOfAll, 40, 25, 10, 75);

        $this->assertSame([40.0, 25.0, 10.0], [$r->forPct(), $r->againstPct(), $r->abstainPct()]);
    }
}
