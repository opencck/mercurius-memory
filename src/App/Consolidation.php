<?php

declare(strict_types=1);

namespace Mercurius\Memory\App;

use Closure;
use InvalidArgumentException;
use Mercurius\Memory\Domain\ConsolidationJournal;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\MemoryStore;
use Mercurius\Memory\Domain\MemoryProposal;
use Mercurius\Memory\Domain\SleepEdit;
use Mercurius\Memory\Domain\SleepEdits;
use Mercurius\Memory\Domain\SleepJudge;
use Mercurius\Memory\Domain\SleepMerger;
use Mercurius\Memory\Domain\MergeVerifier;
use Mercurius\Memory\Domain\SleepNotes;
use Mercurius\Memory\Domain\TextAnalyzer;
use Mercurius\Memory\Domain\Verdict;

use function Mercurius\Memory\t;

/**
 * The nightly check of memory, by code: duplicates become a proposal to forget one of them, facts that disagree in
 * numbers and facts nobody used are listed for the owner. Nothing is changed without the owner; a night with no changes
 * in memory does nothing. The guard against a loss of memory is apart (LossGuard): it runs even when sleep does not.
 *
 * spec: brief/memory.md#консолидация-dreaming
 * ref: references/hermes-dreaming/skills/dreaming/scripts/dream.py@46d2f9e:L3090-L3123 (find_conflicts) — shared words
 *      and differing numbers make a conflict, not a duplicate; L5184-L5190 (_decay_candidates) — unused, old, low trust,
 *      a question and not a deletion; one duplicate pair a night, paused 180 days (scoring.md:L554-L570)
 */
final class Consolidation {
    public const FACTS = 2000;
    public const PAIR_BUDGET = 200_000;
    public const DUPLICATE_JACCARD = 0.8;
    public const CONFLICT_SHARED = 3;
    public const CONFLICT_OVERLAP = 0.45;
    public const UNUSED_DAYS = 28;
    public const UNUSED_TRUST = 0.5;
    public const PAUSE_DUPLICATE = 180;
    public const PAUSE_NOTICE = 14;
    public const LIST_CAP = 5;
    private const LINE = 160;

    /** a verdict under this is not used */
    public const MIN_CONFIDENCE = 0.6;
    /** cards a night: the code's copy, the model's copies and merges together */
    public const CARDS = 3;
    /** a verdict sleep acts on by itself, under the owner's standing permission */
    public const AUTO_CONFIDENCE = 0.85;
    /** edits sleep makes by itself a night */
    public const AUTO_PER_NIGHT = 10;

    /** @var Closure(): int */
    private readonly Closure $now;
    private ?SleepJudge $judge = null;
    private ?SleepMerger $merger = null;
    private ?MergeVerifier $verifier = null;
    private ?SleepNotes $notes = null;
    private ?Findability $findability = null;
    /** @var (Closure(string): bool)|null whether the model of sleep may work on the facts of a scope */
    private ?Closure $may = null;
    /** @var (Closure(): array<string, string>)|null the talk of the day by the scope of its place */
    private ?Closure $talk = null;
    private ?Enrichment $enrichment = null;
    /** @var (Closure(): list<string>)|null the kinds of edits the owner let sleep make by itself */
    private ?Closure $allowed = null;
    private ?SleepEdits $edits = null;
    /** @var list<string> the kinds allowed in this pass */
    private array $allowedNow = [];
    private int $autoLeft = 0;
    /** @var list<array{Fact, Fact, float}> pairs the model found to add a detail to each other, with its confidence: candidates to merge */
    private array $merges = [];
    private static ?TextAnalyzer $analyzer = null;

    /**
     * @param Closure(MemoryProposal): bool $show sends a proposal's card to the owner
     * @param Closure(string): bool $tell writes to the owner; false when the message was not delivered
     * @param (Closure(): int)|null $now unix seconds
     */
    public function __construct(
        private readonly MemoryStore $store,
        private readonly MemoryProposals $memoryProposals,
        private readonly ConsolidationJournal $journal,
        private readonly Closure $show,
        private readonly Closure $tell,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn(): int => time();
    }

    /**
     * The model of sleep, asked about the gray zone: pairs the code cannot settle.
     *
     * spec: brief/memory.md#судья-пары
     */
    public function useJudge(SleepJudge $judge): void {
        $this->judge = $judge;
    }

    /**
     * The model of sleep, asked to write one text for a pair where one fact adds a detail to the other.
     *
     * spec: brief/memory.md#слияние
     */
    /** spec: brief/memory.md#самопроверка-поиска */
    public function useFindability(Findability $findability): void {
        $this->findability = $findability;
    }

    /** new facts a place gets from one night: the talk of a day holds a few lasting things, not a retelling */
    public const NOTES_PER_PLACE = 5;

    /**
     * Sleep of places: the model works on the facts of a scope only while $may says so (a project's sleep is on), and
     * reads the talk of the day of such a place to write its facts. Nothing but facts is changed.
     *
     * spec: brief/memory.md#сон-проекта
     *
     * @param Closure(string): bool $may
     * @param Closure(): array<string, string> $talk scope => the messages of the day there, oldest first
     */
    public function usePlaces(SleepNotes $notes, Closure $may, Closure $talk): void {
        $this->notes = $notes;
        $this->may = $may;
        $this->talk = $talk;
    }

    /**
     * Another model checks every merged text the code let through.
     *
     * spec: brief/memory.md#слияние
     */
    public function useVerifier(MergeVerifier $verifier): void {
        $this->verifier = $verifier;
    }

    public function useMerger(SleepMerger $merger): void {
        $this->merger = $merger;
    }

    /**
     * Nightly words for facts, given by the model of sleep: they run even on a night memory did not change, while
     * facts wait for them.
     *
     * spec: brief/memory.md#ночное-обогащение
     */
    public function useEnrichment(Enrichment $enrichment): void {
        $this->enrichment = $enrichment;
    }

    /**
     * The owner's standing permission: kinds of edits (SleepEdit::KINDS) sleep makes by itself, read at each pass. Sleep
     * ends a fact instead of forgetting it and records the edit, so the owner can undo it.
     *
     * spec: brief/memory.md#постоянное-разрешение
     * @param Closure(): list<string> $allowed
     */
    public function useStandingPermission(Closure $allowed, SleepEdits $edits): void {
        $this->allowed = $allowed;
        $this->edits = $edits;
    }

    /** @return list<array{Fact, Fact, float}> the pairs of the last pass the model found to add a detail to each other */
    public function merges(): array {
        return $this->merges;
    }

    /**
     * @param bool $force check even when memory has not changed since the last pass
     * @param bool $answered the owner's command answers with the report: it is not told again, and the answer is the
     *        delivery
     * @return string what was done, for the log or the owner's command
     */
    public function run(bool $force = false, bool $answered = false): string {
        $started = hrtime(true);
        $facts = $this->store->active(self::FACTS);
        $count = count($facts);
        $chars = array_sum(array_map(static fn(Fact $f): int => mb_strlen($f->text), $facts));
        $last = $this->journal->last();
        $changed = $last === null || $last['facts'] !== $count || $last['chars'] !== $chars
            || array_filter($facts, static fn(Fact $f): bool => $f->updatedAt >= $last['at']) !== [];
        // spec: brief/memory.md#ночное-обогащение — words for facts that wait for them; a night that added some is a changed one
        // spec: brief/memory.md#самопроверка-поиска — the questions of the facts the model may see, asked before the words
        $may = $this->may;
        $seen = $may === null ? $facts : array_values(array_filter($facts, static fn(Fact $f): bool => $may($f->scope)));
        $this->findability?->prepare($seen);
        $before = $this->findability?->measure($seen);
        [$enriched, $words, $spellings] = $this->enrichment?->run($this->busy(), $this->may, $before[3] ?? []) ?? [0, 0, []];
        $findability = [];
        if ($this->findability !== null && $before !== null && $before[1] > 0) {
            $after = $this->findability->measure($seen);
            $findability[] = sprintf(t('app.consolidation.findability'), $after[0], $after[1], $before[0], $after[2], $before[2]);
            $named = $this->findability->settle($seen, $after[3]);
            if ($named !== []) {
                $findability[] = sprintf(t('app.consolidation.not_found'), implode(', ', array_map(static fn(int $id): string => '#' . $id, $named)));
            }
        }
        // spec: brief/memory.md#сон-проекта — what a sleeping place said today becomes its facts before the check
        $noted = $this->noted();
        $changed = $changed || $enriched > 0 || $noted !== [];
        if ($noted !== []) {
            $facts = $this->store->active(self::FACTS);
            $count = count($facts);
            $chars = array_sum(array_map(static fn(Fact $f): int => mb_strlen($f->text), $facts));
        }
        if (!$force && !$changed) {
            $this->journal->save(ConsolidationJournal::SKIPPED, $count, $chars, self::ms($started), [], $this->enrichment?->spent()[0] ?? 0);
            return t('app.consolidation.pamyat_ne_menyalas_proveryat_nechego');
        }

        $report = $noted;
        $this->allowedNow = $this->allowed === null || $this->edits === null ? [] : ($this->allowed)();
        $this->autoLeft = self::AUTO_PER_NIGHT;
        /** @var list<array{string, int, int}> $pending findings that count as shown once the report is delivered */
        $pending = [];
        $duplicate = $this->duplicate($facts);
        if ($duplicate !== null) {
            $report[] = $duplicate;
        }
        // spec: brief/memory.md#судья-пары — the model's word on the gray zone; a conflict of the code it ruled out is not shown
        $cards = $duplicate === null ? self::CARDS : self::CARDS - 1;
        [$judged, $settled] = $this->judged($facts, $cards, $pending);
        array_push($report, ...$this->conflicts($facts, $pending, $settled), ...$judged, ...$this->merged($cards), ...$this->unused($facts, $pending));
        if ($enriched > 0) {
            $report[] = sprintf(t('app.consolidation.enriched'), $enriched, $words);
        }
        array_push($report, ...$spellings, ...$findability);

        // spec: brief/memory.md#судья-пары — what the model of sleep cost goes into the journal and the report; spent()
        //       hands over what was spent since it was asked last, so a model that is judge and merger counts once
        [$calls, $tokens, $cost] = [0, 0, 0.0];
        foreach ([$this->judge, $this->merger, $this->verifier, $this->enrichment, $this->notes, $this->findability] as $model) {
            [$c, $t, $d] = $model?->spent() ?? [0, 0, 0.0];
            [$calls, $tokens, $cost] = [$calls + $c, $tokens + $t, $cost + $d];
        }
        if ($report === []) {
            $this->journal->save(ConsolidationJournal::DONE, $count, $chars, self::ms($started), $report, $calls);
            return sprintf(t('app.consolidation.provereno_faktov_zamechaniy_net'), $count) . ($calls > 0 ? ' ' . sprintf(t('app.consolidation.model_spent'), $calls, $tokens, $cost) : '');
        }
        if ($calls > 0) {
            $report[] = sprintf(t('app.consolidation.model_spent'), $calls, $tokens, $cost);
        }
        $text = t('app.consolidation.pamyat_nochnaya_proverka') . implode("\n\n", $report);
        // spec: brief/memory.md#консолидация-dreaming — a finding counts as shown only once the report reached the owner; an
        //       undelivered pass is a failed one, so the next night looks again even if memory did not change
        // spec: brief/memory.md#консолидация-dreaming — /sleep answers with the report; told as well, it came twice
        $delivered = $answered || ($this->tell)($text);
        if ($delivered) {
            foreach ($pending as [$kind, $a, $b]) {
                $this->journal->shown($kind, $a, $b);
            }
        }
        $this->journal->save($delivered ? ConsolidationJournal::DONE : ConsolidationJournal::FAILED, $count, $chars, self::ms($started), $report, $calls);
        return $text;
    }

    /**
     * One pair of near-copies a night: the weaker one is proposed to be forgotten.
     *
     * @param list<Fact> $facts
     */
    private function duplicate(array $facts): ?string {
        $pending = $this->busy();
        $checked = 0;
        foreach ($facts as $i => $a) {
            foreach (array_slice($facts, $i + 1) as $b) {
                if (++$checked > self::PAIR_BUDGET) {
                    return null;
                }
                if ($a->scope !== $b->scope || isset($pending[$a->id]) || isset($pending[$b->id]) || !self::duplicates($a, $b)) {
                    continue;
                }
                [$keep, $drop] = self::keep($a, $b);
                if (!$this->journal->due('duplicate', min($a->id, $b->id), max($a->id, $b->id), self::PAUSE_DUPLICATE)) {
                    continue;
                }
                // spec: brief/memory.md#постоянное-разрешение — a near copy is ended by sleep itself when the owner allowed it
                if ($this->allows(SleepEdit::COPY)) {
                    $line = $this->endCopy($keep, $drop);
                    if ($line !== null) {
                        return $line;
                    }
                }
                try {
                    $memoryProposal = $this->memoryProposals->propose(
                        MemoryProposal::FORGET,
                        $drop->id,
                        '',
                        sprintf(t('app.consolidation.nochnaya_proverka_povtoryaet_fakt'), $keep->id, self::cut($keep->text)),
                        [$drop->scope],
                        null,
                        null,
                        bySleep: true,
                    );
                } catch (InvalidArgumentException) {
                    continue;
                }
                // the card is its own message: the pair counts as shown once the card reached the owner
                if (($this->show)($memoryProposal)) {
                    $this->journal->shown('duplicate', min($a->id, $b->id), max($a->id, $b->id));
                }
                return sprintf(t('app.consolidation.fakt_povtoryaet_predlozhil_zabyt_kartoch'), $drop->id, $keep->id, $drop->id, $memoryProposal->id);
            }
        }
        return null;
    }

    /**
     * The gray zone asked of the model: copies become cards «forget» (within the cards left for the night), conflicts and
     * replacements go into the report, a detail added is a candidate to merge. When the model answered for fewer than
     * half of the pairs, the night stays the code's and says so.
     *
     * @param list<Fact> $facts
     * @param int $cards cards left for the night; what is left after the copies goes to merges
     * @param list<array{string, int, int}> $pending
     * @param-out list<array{string, int, int}> $pending
     * @return array{list<string>, array<string, true>} lines of the report, pairs the model settled (not to be shown as conflicts)
     */
    private function judged(array $facts, int &$cards, array &$pending): array {
        $this->merges = [];
        if ($this->judge === null) {
            return [[], []];
        }
        $gray = (new GrayZone())->pairs($facts);
        // spec: brief/memory.md#сон-проекта — a pair of a place whose sleep is off is left to the code
        if ($this->may !== null) {
            $may = $this->may;
            $gray = array_values(array_filter($gray, static fn(array $p): bool => $may($p[0]->scope) && $may($p[1]->scope)));
        }
        if ($gray === []) {
            return [[], []];
        }
        $verdicts = $this->judge->judge(array_map(static fn(array $p): array => [$p[0], $p[1]], $gray));
        $answered = count(array_filter($verdicts, static fn(?Verdict $v): bool => $v !== null));
        if ($answered * 2 < count($gray)) {
            return [[t('app.consolidation.model_silent')], []];
        }
        $lines = [];
        $settled = [];
        foreach ($gray as $i => [$a, $b]) {
            $verdict = $verdicts[$i] ?? null;
            if ($verdict === null || $verdict->confidence < self::MIN_CONFIDENCE) {
                continue;
            }
            $settled[self::pairKey($a, $b)] = true;
            switch ($verdict->label) {
                case Verdict::SAME:
                    [$keep, $drop] = self::keep($a, $b);
                    if ($verdict->confidence >= self::AUTO_CONFIDENCE && $this->allows(SleepEdit::COPY)
                        && $this->journal->due('duplicate', min($a->id, $b->id), max($a->id, $b->id), self::PAUSE_DUPLICATE)) {
                        $line = $this->endCopy($keep, $drop);
                        if ($line !== null) {
                            $lines[] = $line;
                            break;
                        }
                    }
                    $card = $cards > 0 ? $this->forget($keep, $drop, 'app.consolidation.judged_same') : null;
                    if ($card !== null) {
                        $cards--;
                        $lines[] = sprintf(t('app.consolidation.fakt_povtoryaet_predlozhil_zabyt_kartoch'), $drop->id, $keep->id, $drop->id, $card);
                    }
                    break;
                case Verdict::ADDS_DETAIL:
                    $this->merges[] = [$a, $b, $verdict->confidence];
                    break;
                case Verdict::CONTRADICTS:
                case Verdict::SUPERSEDES:
                    if (!$this->journal->due('judged', min($a->id, $b->id), max($a->id, $b->id), self::PAUSE_NOTICE)) {
                        break;
                    }
                    [$new, $old] = $verdict->newer === 'a' ? [$a, $b] : [$b, $a];
                    // spec: brief/memory.md#постоянное-разрешение — a replacement the judge is sure of, said later and in the
                    //       owner's words, ends the old fact by itself when the owner allowed conflicts to be settled
                    if ($verdict->label === Verdict::SUPERSEDES && $verdict->newer !== null && $verdict->confidence >= self::AUTO_CONFIDENCE
                        && $this->allows(SleepEdit::CONFLICT) && $new->updatedAt >= $old->updatedAt && in_array($new->provenance, [Fact::AGENT_OWNER_SAID, Fact::AGENT_OWNER_CONFIRMED], true)) {
                        $line = $this->endReplaced($new, $old);
                        if ($line !== null) {
                            $this->journal->shown('judged', min($a->id, $b->id), max($a->id, $b->id));
                            $lines[] = $line;
                            break;
                        }
                    }
                    $pending[] = ['judged', min($a->id, $b->id), max($a->id, $b->id)];
                    $lines[] = $verdict->label === Verdict::SUPERSEDES
                        ? sprintf(t('app.consolidation.judged_supersedes'), $new->id, self::cut($new->text), $old->id, self::cut($old->text))
                        : sprintf(t('app.consolidation.judged_conflict'), $a->id, self::cut($a->text), $b->id, self::cut($b->text));
                    break;
            }
        }
        return [$lines, $settled];
    }

    /**
     * Pairs where one fact adds a detail to the other become cards «merge», within the cards left for the night: the
     * model writes one text in the language of the fact that stays, the code checks it (MergeGuard), the owner decides.
     * A pair of two places is not merged: the text would reach people of the other place. A shown pair rests as a copy.
     *
     * spec: brief/memory.md#слияние
     * @return list<string>
     */
    private function merged(int $cards): array {
        $auto = $this->allows(SleepEdit::MERGE);
        if ($this->merger === null || ($cards <= 0 && !$auto) || $this->merges === []) {
            return [];
        }
        $pairs = [];
        $sure = [];
        $busy = $this->busy();
        foreach ($this->merges as [$a, $b, $confidence]) {
            if ($a->scope !== $b->scope || isset($busy[$a->id]) || isset($busy[$b->id]) || !$this->journal->due('merge', min($a->id, $b->id), max($a->id, $b->id), self::PAUSE_DUPLICATE)) {
                continue;
            }
            $sure[count($pairs)] = $auto && $confidence >= self::AUTO_CONFIDENCE;
            $pairs[] = self::keep($a, $b);
            if (count($pairs) >= ($auto ? max($cards, $this->autoLeft) : $cards)) {
                break;
            }
        }
        if ($pairs === []) {
            return [];
        }
        $texts = $this->merger->merge($pairs);
        $lines = [];
        $refused = 0;
        $passed = [];
        foreach ($pairs as $i => [$keep, $drop]) {
            $text = $texts[$i] ?? null;
            if ($text === null) {
                continue;
            }
            if (MergeGuard::problem($keep, $drop, $text) !== null || $this->memoryProposals->problem($text) !== null) {
                $refused++;
                continue;
            }
            $passed[$i] = [$keep, $drop, $text];
        }
        // spec: brief/memory.md#слияние — another model reads what the code let through; what it refuses is not shown
        $checks = $passed === [] || $this->verifier === null ? [] : array_combine(array_keys($passed), array_pad($this->verifier->verify(array_values($passed)), count($passed), null));
        $unverified = 0;
        foreach ($passed as $i => [$keep, $drop, $text]) {
            $checked = $checks[$i] ?? null;
            if ($checked === false) {
                $unverified++;
                continue;
            }
            // spec: brief/memory.md#постоянное-разрешение — a merge sleep is sure of is made by itself when the owner
            //       allowed it and another model found nothing lost; one nobody else checked goes to the owner
            if ($checked === true && ($sure[$i] ?? false) && $this->autoLeft > 0) {
                $line = $this->autoMerge($keep, $drop, $text);
                if ($line !== null) {
                    $this->journal->shown('merge', min($keep->id, $drop->id), max($keep->id, $drop->id));
                    $lines[] = $line;
                    continue;
                }
            }
            if ($cards <= 0) {
                continue;
            }
            $cards--;
            try {
                $memoryProposal = $this->memoryProposals->proposeMerge($keep, $drop, $text, sprintf(t('app.consolidation.merge_reason'), $keep->id, $drop->id));
            } catch (InvalidArgumentException) {
                $refused++;
                continue;
            }
            if (($this->show)($memoryProposal)) {
                $this->journal->shown('merge', min($keep->id, $drop->id), max($keep->id, $drop->id));
                $lines[] = sprintf(t('app.consolidation.merge_card'), $keep->id, $drop->id, $memoryProposal->id);
            }
        }
        if ($refused > 0) {
            $lines[] = sprintf(t('app.consolidation.merge_refused'), $refused);
        }
        if ($unverified > 0) {
            $lines[] = sprintf(t('app.consolidation.merge_unverified'), $unverified);
        }
        return $lines;
    }

    private function allows(string $kind): bool {
        return $this->autoLeft > 0 && $this->edits !== null && in_array($kind, $this->allowedNow, true);
    }

    /**
     * Sleep ends the weaker of two copies by itself and records the edit; the pair rests as after a card.
     */
    private function endCopy(Fact $keep, Fact $drop): ?string {
        if ($this->edits === null || !$this->store->endFact($drop->id, sprintf(t('app.consolidation.auto_copy_reason'), $keep->id))) {
            return null;
        }
        $this->autoLeft--;
        $this->journal->shown('duplicate', min($keep->id, $drop->id), max($keep->id, $drop->id));
        $edit = $this->edits->record(SleepEdit::COPY, $keep->id, null, $drop->id, mb_strlen($drop->text));
        return sprintf(t('app.consolidation.auto_copy'), $drop->id, self::cut($drop->text), $keep->id, $edit, $edit);
    }

    /** Sleep ends a fact a newer one replaced, by itself, and records the edit. */
    private function endReplaced(Fact $new, Fact $old): ?string {
        if ($this->edits === null || !$this->store->endFact($old->id, sprintf(t('app.consolidation.auto_conflict_reason'), $new->id))) {
            return null;
        }
        $this->autoLeft--;
        $edit = $this->edits->record(SleepEdit::CONFLICT, $new->id, null, $old->id, mb_strlen($old->text));
        return sprintf(t('app.consolidation.auto_conflict'), $old->id, self::cut($old->text), $new->id, self::cut($new->text), $edit, $edit);
    }

    /**
     * The facts the model of sleep writes from the talk of the day in each sleeping place: written at once, as the agent
     * writes a new fact, marked as sleep's and named in the report, so the owner corrects after.
     *
     * @return list<string> lines of the report
     */
    private function noted(): array {
        [$notes, $may, $talks] = [$this->notes, $this->may, $this->talk];
        if ($notes === null || $may === null || $talks === null) {
            return [];
        }
        $lines = [];
        foreach ($talks() as $scope => $talk) {
            if (trim($talk) === '' || !$may($scope)) {
                continue;
            }
            $known = array_values(array_filter($this->store->active(self::FACTS), static fn(Fact $f): bool => $f->scope === $scope));
            $written = 0;
            foreach ($notes->notes($talk, $known) as [$text, $keywords]) {
                $text = trim($text);
                if ($text === '' || $written >= self::NOTES_PER_PLACE) {
                    continue;
                }
                try {
                    $memoryProposal = $this->memoryProposals->propose(MemoryProposal::ADD, null, $text, t('app.consolidation.note_reason'), [$scope], null, null, keywords: $keywords, bySleep: true);
                } catch (InvalidArgumentException) {
                    continue;
                }
                if ($memoryProposal->factId !== null) {
                    $written++;
                    $lines[] = sprintf(t('app.consolidation.noted'), $memoryProposal->factId, $scope, self::cut($text));
                }
            }
        }
        return $lines;
    }

    /** Sleep merges two facts by itself: the kept one gets the text (a new version), the other ends. */
    private function autoMerge(Fact $keep, Fact $drop, string $text): ?string {
        if ($this->edits === null) {
            return null;
        }
        $keys = array_values(array_unique([...$this->memoryProposals->keysOf($text, [...$keep->words, ...$drop->words]), ...$keep->keys, ...$drop->keys]));
        $changed = $this->store->changeFact($keep->id, $text, $keys, sprintf(t('app.consolidation.auto_merge_reason'), $drop->id), MemoryProposal::SLEEP, array_values(array_unique([...$keep->words, ...$drop->words])));
        if ($changed === null) {
            return null;
        }
        $this->store->endFact($drop->id, sprintf(t('app.consolidation.auto_merge_reason'), $keep->id));
        $this->autoLeft--;
        $edit = $this->edits->record(SleepEdit::MERGE, $keep->id, $changed->version, $drop->id, mb_strlen($drop->text));
        return sprintf(t('app.consolidation.auto_merge'), $keep->id, $drop->id, self::cut($text), $edit, $edit);
    }

    /**
     * Undoes an edit sleep made by itself: the ended fact holds again, a merged one gets its text back. A kept fact that
     * changed since is not overwritten.
     *
     * spec: brief/memory.md#постоянное-разрешение
     */
    public function undo(int $id): string {
        $edit = $this->edits?->find($id);
        if ($this->edits === null || $edit === null || $edit->undone) {
            return sprintf(t('app.consolidation.undo_none'), $id);
        }
        if ($edit->kind === SleepEdit::MERGE && $edit->kept !== null) {
            $kept = $this->store->fact($edit->kept);
            $before = null;
            foreach ($kept === null ? [] : $this->store->versions($kept->id) as $version) {
                if ($version['version'] === (int) $edit->keptVersion - 1) {
                    $before = $version['text'];
                }
            }
            if ($kept === null || !$kept->active || $kept->version !== $edit->keptVersion || $before === null) {
                return sprintf(t('app.consolidation.undo_moved_on'), $id, $edit->kept);
            }
            $this->store->changeFact($kept->id, $before, $this->memoryProposals->keysOf($before, $kept->words), t('app.consolidation.undo_reason'), MemoryProposal::SLEEP);
        }
        if ($edit->ended !== null) {
            $this->store->restoreFact($edit->ended, t('app.consolidation.undo_reason'));
        }
        $this->edits->undo($id);
        return sprintf(t('app.consolidation.undone'), $id);
    }

    /** @return array<int, true> facts a pending card already asks about */
    private function busy(): array {
        $busy = [];
        foreach ($this->store->pending() as $memoryProposal) {
            foreach ([$memoryProposal->factId, $memoryProposal->mergeWith] as $id) {
                if ($id !== null) {
                    $busy[$id] = true;
                }
            }
        }
        return $busy;
    }

    /** A card «forget» for the weaker of two copies; its number when it reached the owner. */
    private function forget(Fact $keep, Fact $drop, string $reason): ?int {
        if (!$this->journal->due('duplicate', min($keep->id, $drop->id), max($keep->id, $drop->id), self::PAUSE_DUPLICATE)) {
            return null;
        }
        try {
            $memoryProposal = $this->memoryProposals->propose(MemoryProposal::FORGET, $drop->id, '', sprintf(t($reason), $keep->id, self::cut($keep->text)), [$drop->scope], null, null, bySleep: true);
        } catch (InvalidArgumentException) {
            return null;
        }
        if (($this->show)($memoryProposal)) {
            $this->journal->shown('duplicate', min($keep->id, $drop->id), max($keep->id, $drop->id));
            return $memoryProposal->id;
        }
        return null;
    }

    private static function pairKey(Fact $a, Fact $b): string {
        return min($a->id, $b->id) . ':' . max($a->id, $b->id);
    }

    /**
     * Facts about the same thing with different numbers: which is right is the owner's call.
     *
     * @param list<Fact> $facts
     * @param list<array{string, int, int}> $pending
     * @param-out list<array{string, int, int}> $pending
     * @param array<string, true> $settled pairs the model settled: not shown as conflicts
     * @return list<string>
     */
    private function conflicts(array $facts, array &$pending, array $settled = []): array {
        $found = [];
        $checked = 0;
        foreach ($facts as $i => $a) {
            foreach (array_slice($facts, $i + 1) as $b) {
                if (++$checked > self::PAIR_BUDGET || count($found) >= self::LIST_CAP) {
                    break 2;
                }
                if ($a->scope !== $b->scope || isset($settled[self::pairKey($a, $b)])) {
                    continue;
                }
                $numbers = self::conflict($a, $b);
                // spec: brief/memory.md#консолидация-dreaming — one name, the same claim, another detail
                $detail = !$numbers && !self::duplicates($a, $b) && self::detail($a, $b);
                if ((!$numbers && !$detail) || !$this->journal->due('conflict', $a->id, $b->id, self::PAUSE_NOTICE)) {
                    continue;
                }
                $pending[] = ['conflict', $a->id, $b->id];
                $found[] = sprintf(
                    t($detail ? 'app.consolidation.conflict_detail' : (self::flip($a, $b) ? 'app.consolidation.conflict_negation' : 'app.consolidation.vozmozhno_protivorechat_drug_drugu_razny')),
                    $a->id,
                    self::cut($a->text),
                    $b->id,
                    self::cut($b->text),
                );
            }
        }
        return $found;
    }

    /**
     * Old facts of low trust that no run was ever given: a question, never a deletion.
     *
     * @param list<Fact> $facts
     * @param list<array{string, int, int}> $pending
     * @param-out list<array{string, int, int}> $pending
     * @return list<string>
     */
    private function unused(array $facts, array &$pending): array {
        $old = array_values(array_filter(
            $facts,
            fn(Fact $f): bool => $f->trust <= self::UNUSED_TRUST && $f->updatedAt < ($this->now)() - self::UNUSED_DAYS * 86400,
        ));
        if ($old === []) {
            return [];
        }
        $used = array_flip($this->store->recalledAny(array_map(static fn(Fact $f): int => $f->id, $old)));
        $lines = [];
        foreach ($old as $fact) {
            if (count($lines) >= self::LIST_CAP) {
                break;
            }
            if (!isset($used[$fact->id]) && $this->journal->due('unused', $fact->id, 0, self::PAUSE_NOTICE)) {
                $pending[] = ['unused', $fact->id, 0];
                $lines[] = sprintf('#%d %s', $fact->id, self::cut($fact->text));
            }
        }
        return $lines === [] ? [] : [t('app.consolidation.davno_ne_prigozhdalis_nuzhny_li') . implode("\n", $lines)];
    }

    /** Near-copies: the same numbers, and nearly the same words. */
    public static function duplicates(Fact $a, Fact $b): bool {
        if (self::numbers($a) !== self::numbers($b) || self::flip($a, $b)) {
            return false;
        }
        $shared = count(array_intersect($a->keys, $b->keys));
        $all = count(array_unique([...$a->keys, ...$b->keys]));
        return $all > 0 && min(count($a->keys), count($b->keys)) >= 2 && (float) $shared / (float) $all >= self::DUPLICATE_JACCARD;
    }

    /**
     * About the same thing, with numbers that differ or a word one of them negates.
     *
     * ref: references/hermes-dreaming/skills/dreaming/scripts/dream.py@46d2f9e:L3090-L3123 (find_conflicts) — a
     *      negation that differs is a conflict before the numbers are looked at
     */
    public static function conflict(Fact $a, Fact $b): bool {
        $numbersA = self::numbers($a);
        $numbersB = self::numbers($b);
        $wordsA = array_diff($a->keys, $numbersA);
        $wordsB = array_diff($b->keys, $numbersB);
        $shared = count(array_intersect($wordsA, $wordsB));
        $smaller = min(count($wordsA), count($wordsB));
        if ($shared < self::CONFLICT_SHARED || $smaller === 0 || (float) $shared / (float) $smaller < self::CONFLICT_OVERLAP) {
            return false;
        }
        return self::flip($a, $b) || ($numbersA !== [] && $numbersB !== [] && $numbersA !== $numbersB);
    }

    /**
     * About one name, the same claim, another detail: «Сергей живёт в Лиссабоне» and «Сергей живёт в Порту», a
     * preference that changed. A name — a word with a capital letter anywhere, or an identifier; the claim — the other
     * words. The pair shares a name and most of the smaller claim, and each has a name or a word the other lacks.
     *
     * ref: references/hermes-plugin-holographic/retrieval.py@9b49943:L881-L929 (contradict), L1164-L1193 (_claim) — entity
     *      overlap times the likeness of the claims; here without vectors, by keys: the first name of each fact must be
     *      the same, and the pair is a candidate for the owner, never a change
     */
    public static function detail(Fact $a, Fact $b): bool {
        $entitiesA = self::entities($a);
        $entitiesB = self::entities($b);
        // the fact is about its first name: a place both name («в Порту») is not who the fact is about
        if ($entitiesA === [] || $entitiesB === [] || $entitiesA[0] !== $entitiesB[0]) {
            return false;
        }
        $claimA = array_values(array_diff($a->keys, $entitiesA, self::numbers($a)));
        $claimB = array_values(array_diff($b->keys, $entitiesB, self::numbers($b)));
        $shared = array_intersect($claimA, $claimB);
        $smaller = min(count($claimA), count($claimB));
        if ($shared === [] || $smaller === 0 || (float) count($shared) / (float) $smaller < 0.5) {
            return false;
        }
        $onlyA = array_diff([...$entitiesA, ...$claimA], [...$entitiesB, ...$claimB]);
        $onlyB = array_diff([...$entitiesB, ...$claimB], [...$entitiesA, ...$claimA]);
        return $onlyA !== [] && $onlyB !== [];
    }

    /** @return list<string> the keys of the names of a fact in their order: capitalized words anywhere, identifiers */
    private static function entities(Fact $fact): array {
        $split = preg_split('/[^\p{L}\p{N}-]+/u', $fact->text, -1, PREG_SPLIT_NO_EMPTY);
        $words = $split === false ? [] : $split;
        $analyzer = new TextAnalyzer();
        $keys = [];
        foreach ($words as $word) {
            if (preg_match('/^\p{Lu}/u', $word) === 1 || TextAnalyzer::isIdentifier(mb_strtolower($word))) {
                foreach ($analyzer->keys($word) as $key) {
                    $keys[$key] = true;
                }
            }
        }
        $held = array_flip($fact->keys);
        return array_values(array_filter(array_map(strval(...), array_keys($keys)), static fn(string $k): bool => isset($held[$k])));
    }

    /** One of the two negates a word both speak of («любит острое» and «не любит острое»). */
    private static function flip(Fact $a, Fact $b): bool {
        if (!TextAnalyzer::negates($a->text) && !TextAnalyzer::negates($b->text)) {
            return false;
        }
        self::$analyzer ??= new TextAnalyzer();
        $negatedA = self::$analyzer->negated($a->text);
        $negatedB = self::$analyzer->negated($b->text);
        $differ = array_merge(array_diff($negatedA, $negatedB), array_diff($negatedB, $negatedA));
        return array_intersect($differ, $a->keys, $b->keys) !== [];
    }

    /**
     * Which of two copies stays: more keys, then the owner's word over the agent's, then more trust, then the older.
     *
     * @return array{Fact, Fact} keep, drop
     */
    private static function keep(Fact $a, Fact $b): array {
        $rank = static fn(Fact $f): array => [count($f->keys), $f->provenance === Fact::AGENT ? 0 : 1, $f->trust, -$f->id];
        return $rank($a) >= $rank($b) ? [$a, $b] : [$b, $a];
    }

    /** @return list<string> the keys with digits, sorted */
    private static function numbers(Fact $fact): array {
        $numbers = array_values(array_filter($fact->keys, static fn(string $k): bool => preg_match('~\d~', $k) === 1));
        sort($numbers);
        return $numbers;
    }

    private static function cut(string $text): string {
        $text = str_replace("\n", ' ', $text);
        return mb_strlen($text) > self::LINE ? mb_substr($text, 0, self::LINE) . '…' : $text;
    }

    private static function ms(int $started): int {
        return intdiv(hrtime(true) - $started, 1_000_000);
    }
}
