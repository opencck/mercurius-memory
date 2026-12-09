<?php

declare(strict_types=1);

namespace Mercurius\Memory\Infrastructure;

use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\Hrr;
use Mercurius\Memory\Domain\MemoryStore;
use Mercurius\Memory\Domain\MemoryProposal;

final class InMemoryMemoryStore implements MemoryStore {
    /** @var array<int, Fact> */
    public array $facts = [];
    /** @var array<int, list<array{version: int, text: string, reason: string, source: ?string}>> fact id => its versions */
    private array $history = [];
    /** @var array<string, true> */
    public array $tombstones = [];
    /** @var array<int, MemoryProposal> */
    public array $memoryProposals = [];
    /** @var array<int, array{string, string}> */
    public array $cards = [];
    /** @var array<string, string> */
    public array $coreTexts = [];
    /** @var list<array{int, int}> conversation, fact */
    public array $recalls = [];
    private int $nextFact = 1;
    private int $nextProposal = 1;

    public function addFact(string $scope, string $category, string $text, array $keys, float $trust, string $provenance, ?int $runId, array $words = []): Fact {
        $id = $this->nextFact++;
        $this->history[$id] = [['version' => 1, 'text' => $text, 'reason' => 'добавлен', 'source' => $provenance]];
        return $this->facts[$id] = new Fact($id, $scope, $category, $text, $keys, $trust, $provenance, true, 1, time(), $words);
    }

    public function fact(int $id): ?Fact {
        return $this->facts[$id] ?? null;
    }

    public function similarities(array $factIds, array $phasor): array {
        $found = [];
        foreach ($factIds as $id) {
            if (isset($this->facts[$id])) {
                $found[$id] = Hrr::dot($this->phasorOf($this->facts[$id]), $phasor);
            }
        }
        return $found;
    }

    /** @var array<string, list<float>> the phasor of a fact by its keys: encoding is the slow part of a search here */
    private array $phasors = [];

    /** @return list<float> */
    private function phasorOf(Fact $fact): array {
        $key = implode("\x1f", $fact->keys);
        return $this->phasors[$key] ??= Hrr::phasor(Hrr::fact($fact->keys));
    }

    public function related(array $scopes, array $probes, float $threshold, int $limit): array {
        $scored = [];
        foreach ($this->facts as $fact) {
            if (!$fact->active || !in_array($fact->scope, $scopes, true) || $probes === []) {
                continue;
            }
            $phasor = $this->phasorOf($fact);
            $sim = max(array_map(static fn(array $probe): float => Hrr::dot($phasor, $probe), $probes));
            if ($sim >= $threshold) {
                $scored[] = [$sim, $fact];
            }
        }
        usort(
            $scored,
            /**
             * @param array{float, Fact} $a
             * @param array{float, Fact} $b
             */
            static fn(array $a, array $b): int => [$b[0], $b[1]->id] <=> [$a[0], $a[1]->id],
        );
        return array_slice(array_map(static fn(array $pair): Fact => $pair[1], $scored), 0, $limit);
    }

    public function active(int $limit): array {
        $found = array_filter($this->facts, static fn(Fact $f): bool => $f->active);
        ksort($found);
        return array_slice(array_values($found), 0, $limit);
    }

    public function recalledAny(array $factIds): array {
        $ever = array_map(static fn(array $r): int => $r[1], $this->recalls);
        return array_values(array_intersect($factIds, $ever));
    }

    public function encodeMissing(int $limit): int {
        return 0;
    }

    public function candidates(array $scopes, array $keys, int $limit, array $weights = []): array {
        $scored = [];
        foreach ($this->facts as $f) {
            $shared = $f->active && in_array($f->scope, $scopes, true) ? array_intersect($keys, $f->keys) : [];
            if ($shared !== []) {
                $scored[] = [array_sum(array_map(static fn(string $k): float => $weights[$k] ?? 1.0, array_unique($shared))), $f];
            }
        }
        usort(
            $scored,
            /**
             * @param array{float, Fact} $a
             * @param array{float, Fact} $b
             */
            static fn(array $a, array $b): int => [$b[0], $b[1]->id] <=> [$a[0], $a[1]->id],
        );
        return array_slice(array_map(static fn(array $pair): Fact => $pair[1], $scored), 0, $limit);
    }

    public function frequencies(array $scopes, array $keys): array {
        $active = array_filter($this->facts, static fn(Fact $f): bool => $f->active && in_array($f->scope, $scopes, true));
        $df = ['' => count($active)];
        foreach ($keys as $key) {
            $df[$key] = count(array_filter($active, static fn(Fact $f): bool => in_array($key, $f->keys, true)));
        }
        return $df;
    }

    public function recent(array $scopes, int $limit): array {
        $found = array_filter($this->facts, static fn(Fact $f): bool => $f->active && in_array($f->scope, $scopes, true));
        krsort($found);
        return array_slice(array_values($found), 0, $limit);
    }

    public function faded(array $scopes, float $below, int $limit): array {
        $facts = array_values(array_filter($this->facts, static fn(Fact $f): bool => $f->active && in_array($f->scope, $scopes, true) && $f->trust < $below));
        usort($facts, static fn(Fact $a, Fact $b): int => [$a->trust, $a->id] <=> [$b->trust, $b->id]);
        return array_slice($facts, 0, $limit);
    }

    public function rekey(\Closure $keys): int {
        $changed = 0;
        foreach ($this->facts as $id => $f) {
            $new = $keys($f->text);
            foreach ($f->words as $word) {
                $new = [...$new, ...$keys($word)];
            }
            $new = array_values(array_unique($new));
            if (!$f->active || $new === [] || $new === $f->keys) {
                continue;
            }
            $this->facts[$id] = $f->with(keys: $new);
            $changed++;
        }
        return $changed;
    }

    public function unenriched(int $wanted, int $limit): array {
        $facts = array_values(array_filter($this->facts, static fn(Fact $f): bool => $f->active && $f->enriched < $wanted));
        usort($facts, static fn(Fact $a, Fact $b): int => $a->id <=> $b->id);
        return array_slice($facts, 0, $limit);
    }

    public function enrich(int $id, int $version, array $words, array $keys, int $level): bool {
        $f = $this->facts[$id] ?? null;
        if ($f === null || !$f->active || $f->version !== $version) {
            return false;
        }
        $this->facts[$id] = $f->with(keys: $keys, words: $words, enriched: $level);
        return true;
    }

    public function versions(int $factId): array {
        return $this->history[$factId] ?? [];
    }

    public function changeFact(int $id, string $text, array $keys, string $reason, ?string $source = null, ?array $words = null): ?Fact {
        $f = $this->facts[$id] ?? null;
        if ($f === null || !$f->active) {
            return null;
        }
        $this->history[$id][] = ['version' => $f->version + 1, 'text' => $text, 'reason' => $reason, 'source' => $source];
        return $this->facts[$id] = $f->with(text: $text, keys: $keys, version: $f->version + 1, updatedAt: time(), words: $words, enriched: Fact::BARE);
    }

    /** @var array<int, int> */
    public array $helpful = [];

    public function rateFact(int $id, float $delta, bool $helpful): ?float {
        $f = $this->facts[$id] ?? null;
        if ($f === null || !$f->active) {
            return null;
        }
        $trust = max(0.0, min(1.0, round($f->trust + $delta, 6)));
        $this->facts[$id] = $f->with(trust: $trust);
        $this->helpful[$id] = ($this->helpful[$id] ?? 0) + ($helpful ? 1 : 0);
        return $trust;
    }

    public function restoreFact(int $id, string $reason): ?Fact {
        $f = $this->facts[$id] ?? null;
        if ($f === null || $f->active) {
            return null;
        }
        $this->history[$id][] = ['version' => $f->version + 1, 'text' => $f->text, 'reason' => $reason, 'source' => null];
        return $this->facts[$id] = $f->with(active: true, version: $f->version + 1, updatedAt: time());
    }

    public function endFact(int $id, string $reason): bool {
        $f = $this->facts[$id] ?? null;
        if ($f === null || !$f->active) {
            return false;
        }
        $this->facts[$id] = $f->with(active: false, updatedAt: time());
        return true;
    }

    public function forgetFact(int $id, string $fingerprint): bool {
        if (!isset($this->facts[$id])) {
            return false;
        }
        $text = $this->facts[$id]->text;
        foreach ($this->memoryProposals as $pid => $p) {
            if ($p->factId === $id || ($p->factId === null && $p->kind === MemoryProposal::ADD && $p->text === $text)) {
                unset($this->memoryProposals[$pid], $this->cards[$pid]);
            } elseif ($p->mergeWith === $id) {
                // as ON DELETE SET NULL: a merge whose second fact is gone stays, and cannot be applied
                $this->memoryProposals[$pid] = $p->with(null, null, true);
            }
        }
        unset($this->facts[$id], $this->history[$id]);
        $this->tombstones[$fingerprint] = true;
        $this->recalls = array_values(array_filter($this->recalls, static fn(array $r): bool => $r[1] !== $id));
        return true;
    }

    public function forgotten(string $fingerprint): bool {
        return isset($this->tombstones[$fingerprint]);
    }

    public function propose(string $kind, ?int $factId, string $scope, string $text, string $reason, ?int $memberId, ?int $runId, bool $aboutPerson = false, ?string $provenance = null, array $keywords = [], ?int $mergeWith = null, ?int $factVersion = null, ?int $mergeVersion = null): MemoryProposal {
        $id = $this->nextProposal++;
        return $this->memoryProposals[$id] = new MemoryProposal($id, $kind, $factId, $scope, $text, $reason, MemoryProposal::PENDING, $memberId, $runId, $aboutPerson, time(), $provenance, $keywords, $mergeWith, $factVersion, $mergeVersion);
    }

    public function proposal(int $id): ?MemoryProposal {
        return $this->memoryProposals[$id] ?? null;
    }

    public function decide(int $id, string $status): ?MemoryProposal {
        $p = $this->memoryProposals[$id] ?? null;
        if ($p === null || $p->status !== MemoryProposal::PENDING) {
            return null;
        }
        return $this->memoryProposals[$id] = $p->with($status);
    }

    public function setCard(int $id, string $chatId, string $messageId): void {
        $this->cards[$id] = [$chatId, $messageId];
    }

    public function linkProposal(int $proposalId, int $factId): void {
        $p = $this->memoryProposals[$proposalId] ?? null;
        if ($p !== null) {
            $this->memoryProposals[$proposalId] = $p->with(null, $factId);
        }
    }

    public function cards(int $factId): array {
        $text = $this->facts[$factId]->text ?? null;
        $cards = [];
        foreach ($this->memoryProposals as $pid => $p) {
            if (isset($this->cards[$pid]) && ($p->factId === $factId || $p->mergeWith === $factId || ($p->factId === null && $p->kind === MemoryProposal::ADD && $p->text === $text))) {
                $cards[] = $this->cards[$pid];
            }
        }
        return $cards;
    }

    public function reopen(int $id): void {
        $p = $this->memoryProposals[$id] ?? null;
        if ($p !== null && $p->status === MemoryProposal::APPROVED) {
            $this->memoryProposals[$id] = $p->with(MemoryProposal::PENDING);
        }
    }

    public function pending(): array {
        return array_values(array_filter($this->memoryProposals, static fn(MemoryProposal $p): bool => $p->status === MemoryProposal::PENDING));
    }

    public function core(string $section): string {
        return $this->coreTexts[$section] ?? '';
    }

    public function setCore(string $section, string $text): void {
        $this->coreTexts[$section] = $text;
    }

    public function markRecalled(int $conversationId, array $factIds, array $versions = []): void {
        foreach ($factIds as $id) {
            $this->recalls[] = [$conversationId, $id];
            $this->turnRecalls[] = [$conversationId, $id, $versions[$id] ?? null, $this->turns[$conversationId] ?? 0];
        }
    }

    /** @var array<int, int> the turn of each conversation: each recall in it is one */
    private array $turns = [];
    /** @var list<array{int, int, ?int, int}> conversation, fact, version, turn */
    private array $turnRecalls = [];

    public function recalledVersions(int $conversationId, int $turns): array {
        $now = $this->turns[$conversationId] = ($this->turns[$conversationId] ?? 0) + 1;
        $found = [];
        foreach ($this->turnRecalls as [$conversation, $fact, $version, $turn]) {
            if ($conversation === $conversationId && $turn > $now - $turns) {
                $found[$fact][] = $version;
            }
        }
        return $found;
    }

    /** Runs are not known here: the database ties a recall to its run. */
    public function receipt(int $runId): array {
        return [];
    }

    /** @var array<string, bool> "run:fact" => helpful; any recalled fact counts as given to any run */
    private array $marks = [];

    public function markHelpful(int $runId, int $factId, bool $helpful, ?string $reason = null, ?string $note = null): bool {
        $key = $runId . ':' . $factId;
        if (isset($this->marks[$key]) || !in_array($factId, array_map(static fn(array $r): int => $r[1], $this->recalls), true)) {
            return false;
        }
        $this->marks[$key] = $helpful;
        if (!$helpful && $reason !== null) {
            $this->reasonsOf[$factId][$reason] = ($this->reasonsOf[$factId][$reason] ?? 0) + 1;
        }
        return true;
    }

    /** @var array<int, array<string, int>> */
    private array $reasonsOf = [];
    /** @var list<array{int, array<string, list<int>>}> conversation, stages */
    public array $stagesKept = [];

    public function reasons(int $factId): array {
        return $this->reasonsOf[$factId] ?? [];
    }

    public function markStages(int $conversationId, array $stages): void {
        $this->stagesKept[] = [$conversationId, $stages];
    }

    /** Runs are not known here. */
    public function stages(int $runId): array {
        return [];
    }

    /** Nothing here has a time. */
    public function prune(int $days, int $outcomeDays): int {
        return 0;
    }

    public function usage(int $factId): array {
        $marks = array_filter($this->marks, static fn(string $key): bool => str_ends_with($key, ':' . $factId), ARRAY_FILTER_USE_KEY);
        return [
            'recalled' => count(array_filter($this->recalls, static fn(array $r): bool => $r[1] === $factId)),
            'helpful' => count(array_filter($marks)),
            'unhelpful' => count($marks) - count(array_filter($marks)),
        ];
    }

    public function recalled(int $conversationId, int $window): array {
        $mine = array_values(array_filter($this->recalls, static fn(array $r): bool => $r[0] === $conversationId));
        return array_values(array_unique(array_map(static fn(array $r): int => $r[1], array_slice($mine, -$window))));
    }
}
