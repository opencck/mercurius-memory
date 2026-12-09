<?php

declare(strict_types=1);

namespace Mercurius\Memory\App;

use Mercurius\Memory\Domain\MemoryStore;

use function Mercurius\Memory\t;

/**
 * What memory adds to a run: layer 1 for the system prompt and the facts that answer the message.
 *
 * spec: brief/memory.md#профиль-участника-и-текущие-дела — layer 1 is always in context for the owner; facts come before the turn
 * ref: references/hermes-agent/agent/turn_context.py@e96221fa:L125-L136 (compose_user_api_content) — recalled memory
 *      goes after the user's text, marked as reference data, and is kept in the message so the next turn replays the
 *      same bytes; here it is kept in the transcript
 */
final class MemoryContext {
    public const PROFILE = 'member_profile';
    public const SUMMARY = 'core_summary';

    public function __construct(
        private readonly MemoryStore $store,
        private readonly Recall $recall,
    ) {}

    /**
     * @param list<string> $scopes
     * @param list<string> $selfNames the names of the owner and of the one who writes: no facts by these names alone
     * @return string facts as lines, '' when nothing answers the message
     */
    public function facts(string $message, array $scopes, int $conversationId, array $selfNames = []): string {
        return $this->recall->lines($this->recall->find($message, $scopes, $conversationId, selfNames: $selfNames));
    }

    /**
     * Facts found by words, as recall finds them, without marking them recalled in a conversation.
     *
     * @param list<string> $scopes
     * @return list<\Mercurius\Memory\Domain\Fact>
     */
    public function search(string $words, array $scopes, int $budget): array {
        return $this->recall->find($words, $scopes, null, $budget);
    }

    /**
     * Layer 1: the profile and the summary of what is going on — the owner's, or a member's own in their private
     * chat; '' while both are empty.
     *
     * spec: brief/participants.md#несколько-пользователей — each user has their own layered memory
     */
    public function core(string $scope = Audience::AGENT_OWNER): string {
        $parts = [];
        $whose = $scope === Audience::AGENT_OWNER ? t('app.memory_context.vladeltsa') : t('app.memory_context.sobesednika');
        foreach ([self::PROFILE => t('app.memory_context.profil') . $whose, self::SUMMARY => t('app.memory_context.tekuschie_dela')] as $section => $title) {
            $text = trim($this->store->core(self::section($section, $scope)));
            if ($text !== '') {
                $parts[] = $title . ":\n" . $text;
            }
        }
        return implode("\n\n", $parts);
    }

    /** The section of layer 1 for a scope: the owner keeps the plain names. */
    public static function section(string $section, string $scope): string {
        return $scope === Audience::AGENT_OWNER ? $section : $section . '@' . $scope;
    }
}
