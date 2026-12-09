<?php

declare(strict_types=1);

namespace Mercurius\Memory\Domain;

/**
 * Storage of memory: facts with versions and tombstones, proposals to the owner, the always-in-context layer and the
 * recall log. One interface: these live and change together.
 *
 * spec: brief/memory.md#факты
 */
interface MemoryStore {
    /**
     * @param list<string> $keys
     * @param list<string> $words words to find it by besides its text, kept for keying it again
     */
    public function addFact(string $scope, string $category, string $text, array $keys, float $trust, string $provenance, ?int $runId, array $words = []): Fact;

    public function fact(int $id): ?Fact;

    /**
     * HRR similarity of each listed fact to a query phasor, in [-1, 1]; facts without a vector are left out.
     *
     * spec: brief/memory.md#hrr-с-самого-начала — a fact's vector follows its keys on every write
     *
     * @param list<int> $factIds
     * @param list<float> $phasor
     * @return array<int, float>
     */
    public function similarities(array $factIds, array $phasor): array;

    /**
     * Active facts of the scopes whose similarity to any of the probes reaches the threshold, best first.
     *
     * @param list<string> $scopes
     * @param list<list<float>> $probes phasors
     * @return list<Fact>
     */
    public function related(array $scopes, array $probes, float $threshold, int $limit): array;

    /**
     * Active facts of every scope, oldest first: what the nightly check looks at.
     *
     * @return list<Fact>
     */
    public function active(int $limit): array;

    /**
     * Which of the facts were ever given to a run.
     *
     * @param list<int> $factIds
     * @return list<int>
     */
    public function recalledAny(array $factIds): array;

    /** Gives a vector to facts written before vectors existed; returns how many got one. */
    public function encodeMissing(int $limit): int;

    /**
     * Keys every active fact again where they differ from those of its text and its words now (a new rule of the
     * analyzer); not a new version. Returns how many changed.
     *
     * spec: brief/memory.md#ключи-и-однокоренные
     *
     * @param \Closure(string): list<string> $keys
     */
    public function rekey(\Closure $keys): int;

    /**
     * Active facts sleep has not enriched as far as wanted, oldest first.
     *
     * spec: brief/memory.md#ночное-обогащение
     *
     * @return list<Fact>
     */
    public function unenriched(int $wanted, int $limit): array;

    /**
     * Gives a fact the words sleep found and the keys with them; not a new version and not a change of the text. Nothing
     * is done when the fact changed since it was read (another version) or is gone.
     *
     * @param list<string> $words all its words now, the agent's and sleep's
     * @param list<string> $keys
     */
    public function enrich(int $id, int $version, array $words, array $keys, int $level): bool;

    /**
     * Active facts of the scopes sharing at least one key: the greatest sum of the weights of the keys they hold first,
     * then the newest. Without weights every key weighs one.
     *
     * spec: brief/memory.md#оценка-и-отбор-фактов — candidates by what they match, not by age: an old fact of a frequent word is
     *       not pushed out of the window by newer ones
     *
     * @param list<string> $scopes
     * @param list<string> $keys
     * @param array<string, float> $weights the weight of a key, by key
     * @return list<Fact>
     */
    public function candidates(array $scopes, array $keys, int $limit, array $weights = []): array;

    /**
     * How many active facts of the scopes hold each key, and how many there are in all (key "").
     *
     * @param list<string> $scopes
     * @param list<string> $keys
     * @return array<string, int>
     */
    public function frequencies(array $scopes, array $keys): array;

    /**
     * @param list<string> $scopes
     * @return list<Fact> active facts, newest first
     */
    public function recent(array $scopes, int $limit): array;

    /**
     * Active facts whose trust fell under $below, weakest first: recall does not give them any more.
     *
     * @param list<string> $scopes
     * @return list<Fact>
     */
    public function faded(array $scopes, float $below, int $limit): array;

    /**
     * A new version; null when the fact is gone. Sleep looks at the new text again (enriched goes back to BARE).
     *
     * @param list<string> $keys
     * @param ?list<string> $words its words from now on; null — the same as before
     */
    public function changeFact(int $id, string $text, array $keys, string $reason, ?string $source = null, ?array $words = null): ?Fact;

    /**
     * The versions of a fact, oldest first: what it said, why it changed, who made the version.
     *
     * spec: brief/memory.md#факты
     *
     * @return list<array{version: int, text: string, reason: string, source: ?string}>
     */
    public function versions(int $factId): array;

    /**
     * The agent used the fact: trust moves by $delta within [0, 1], a useful one is counted; the time of the last change
     * stays. Null when there is no such active fact.
     */
    public function rateFact(int $id, float $delta, bool $helpful): ?float;

    /**
     * An ended fact holds again: a new version with the same text and the reason. Null when it is gone or active.
     *
     * spec: brief/memory.md#постоянное-разрешение — undoing an edit sleep made by itself
     */
    public function restoreFact(int $id, string $reason): ?Fact;

    /** The fact stops being true; it stays in the history. */
    public function endFact(int $id, string $reason): bool;

    /** The fact and its versions are deleted; only the fingerprint stays. */
    public function forgetFact(int $id, string $fingerprint): bool;

    public function forgotten(string $fingerprint): bool;

    /**
     * @param list<string> $keywords
     * @param ?int $mergeWith for a merge: the fact to forget; the versions are those of both facts the owner is shown
     */
    public function propose(string $kind, ?int $factId, string $scope, string $text, string $reason, ?int $memberId, ?int $runId, bool $aboutPerson = false, ?string $provenance = null, array $keywords = [], ?int $mergeWith = null, ?int $factVersion = null, ?int $mergeVersion = null): MemoryProposal;

    public function proposal(int $id): ?MemoryProposal;

    /** Moves a pending proposal to approved or rejected; null when it was decided already. */
    public function decide(int $id, string $status): ?MemoryProposal;

    public function setCard(int $id, string $chatId, string $messageId): void;

    /** Ties an applied proposal to the fact it made, so forgetting the fact removes the proposal too. */
    public function linkProposal(int $proposalId, int $factId): void;

    /**
     * Cards of the proposals about a fact: tied to it, or adding its exact text.
     * @return list<array{string, string}> chat id, message id
     */
    public function cards(int $factId): array;

    /** An approved proposal whose change could not be applied goes back to pending. */
    public function reopen(int $id): void;

    /** @return list<MemoryProposal> */
    public function pending(): array;

    /** The current text of profile or summary; '' when none. */
    public function core(string $section): string;

    public function setCore(string $section, string $text): void;

    /**
     * @param list<int> $factIds
     * @param array<int, int> $versions fact id => the version given; a fact not in it — version not kept
     */
    public function markRecalled(int $conversationId, array $factIds, array $versions = []): void;

    /**
     * The receipt of recall of a run: the facts it was given and their versions, in order.
     *
     * spec: brief/operations.md#шаги-и-хранение
     *
     * @return list<array{fact: int, version: ?int, helpful: ?bool}>
     */
    public function receipt(int $runId): array;

    /** @return list<int> facts given in the conversation among its last $window recalls */
    public function recalled(int $conversationId, int $window): array;

    /**
     * The versions of facts given in the conversation over its last $turns turns (runs), this one included; a version
     * not kept is null. A new turn of the conversation begins with this call where turns are not runs.
     *
     * spec: brief/memory.md#как-сделано-области-и-факты
     *
     * @return array<int, list<?int>> fact id => the versions given
     */
    public function recalledVersions(int $conversationId, int $turns): array;

    /**
     * Marks whether a fact the run was given helped its answer; once per recall. False when the run was not given the
     * fact or the recall is marked already.
     *
     * spec: brief/memory.md#как-сделано-области-и-факты
     */
    public function markHelpful(int $runId, int $factId, bool $helpful, ?string $reason = null, ?string $note = null): bool;

    /**
     * Why the fact did not help, by the reasons of the agent's marks.
     *
     * spec: brief/memory.md#журнал-выдачи-причины-и-срок
     *
     * @return array<string, int> reason => how many times
     */
    public function reasons(int $factId): array;

    /**
     * Keeps at which step of the selection each candidate of a recall fell out: numbers of facts, no text. The run of
     * the conversation takes them as it takes its recalls.
     *
     * @param array<string, list<int>> $stages step => facts
     */
    public function markStages(int $conversationId, array $stages): void;

    /** @return array<string, list<int>> the steps the candidates of the run's recall fell out at */
    public function stages(int $runId): array;

    /**
     * Removes old lines of the journal of recall: those without an outcome after $days days, those with one after
     * $outcomeDays; the steps of selection after $days.
     *
     * @return int lines removed
     */
    public function prune(int $days, int $outcomeDays): int;

    /**
     * How a fact served: how many times it was given, and how many of those the agent marked as helping or not.
     *
     * @return array{recalled: int, helpful: int, unhelpful: int}
     */
    public function usage(int $factId): array;
}
