<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getRoomId()
 * @method void setRoomId(int $roomId)
 * @method string getType()
 * @method void setType(string $type)
 * @method string getQuestion()
 * @method void setQuestion(string $question)
 * @method string getOptions()
 * @method void setOptions(string $options)
 * @method int getMaxWords()
 * @method void setMaxWords(int $maxWords)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method int getPosition()
 * @method void setPosition(int $position)
 * @method string getCorrectOption()
 * @method void setCorrectOption(string $correctOption)
 * @method ?string getAnswerKey()
 * @method void setAnswerKey(?string $answerKey)
 * @method ?string getExplanation()
 * @method void setExplanation(?string $explanation)
 * @method ?string getImage()
 * @method void setImage(?string $image)
 * @method int getTimeLimit()
 * @method void setTimeLimit(int $timeLimit)
 * @method int getStartedAt()
 * @method void setStartedAt(int $startedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getVersion()
 * @method void setVersion(int $version)
 * @method ?string getUpdatedBy()
 * @method void setUpdatedBy(?string $updatedBy)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Poll extends Entity implements \JsonSerializable {
    protected $roomId = 0;
    // Poll: 'choice' | 'words' | 'scale' · Quiz: 'choice' | 'truefalse' | 'multi' | 'number' | 'text'
    // Both: 'rank' | 'match' | 'slide' (no answers: heading in `question`, text in the options JSON)
    protected $type = '';
    protected $question = '';
    protected $options = '[]';  // JSON: [{"id":"AB12","label":"…"}]
    protected $maxWords = 3;
    protected $status = 'active'; // 'active' | 'locked' | 'ended'
    protected $position = 0;      // order in the deck (0-based)
    protected $correctOption = ''; // quiz choice/truefalse: option ID of the correct answer
    // Quiz, type-specific solution as JSON (server-side, never sent to participants before the reveal):
    //  multi   -> {"correct":["id1","id2"]}
    //  number  -> {"target":1969,"tolerance":2}
    //  text    -> {"accepted":["paris"],"rejected":["berlin"]}  (grows through moderator grading)
    //  multi, rank, match may add "partial":true (quiz switch "Partial credit", hasPartialCredit())
    protected $answerKey = null;
    // Quiz: why the correct answer is correct (plain text, NULL = none). Like the
    // solution it reaches participants only with the reveal — never via jsonSerialize().
    protected $explanation = null;
    // File name of the question image in the AppData area ('' = none), see PollImageService
    protected $image = '';
    protected $timeLimit = 0;      // quiz: seconds (0 = no limit)
    protected $startedAt = 0;      // quiz: when it was made active (Unix time)
    protected $createdAt = 0;
    // Edit stamp (DeckService::updatePoll): counts every saved edit of the
    // question's content, so a composer that loaded an older one gets a 409
    // instead of overwriting someone else's edit. Who and when saved last go
    // to owner and colleague views only, never to the public pages.
    protected $version = 0;
    protected $updatedBy = null;   // account id; NULL = unknown or deleted account
    protected $updatedAt = 0;

    public function __construct() {
        $this->addType('roomId', 'integer');
        $this->addType('maxWords', 'integer');
        $this->addType('position', 'integer');
        $this->addType('timeLimit', 'integer');
        $this->addType('startedAt', 'integer');
        $this->addType('createdAt', 'integer');
        $this->addType('version', 'integer');
        $this->addType('updatedAt', 'integer');
        // Every INSERT carries `options`. The migration declares it TEXT NOT NULL
        // DEFAULT '[]', but Doctrine drops defaults of TEXT columns on MySQL
        // (MariaDB, PostgreSQL and SQLite keep it). The generic setter skips a
        // value equal to the current one, so setOptions('[]') on a new poll is a
        // no-op: a word cloud, number or free-text question left the column out
        // of its INSERT and strict MySQL refused it (error 1364). fromRow()
        // clears this mark again, so loaded polls UPDATE only what changed.
        $this->markFieldUpdated('options');
    }

    /** Explanation as text; '' when there is none (the column is nullable). */
    public function explanationOrEmpty(): string {
        return (string)($this->getExplanation() ?? '');
    }

    /** Never expose the image file name as NULL (the column is nullable). */
    public function imageOrEmpty(): string {
        return (string)($this->getImage() ?? '');
    }

    /** @return list<array{id:string,label:string}> (choice/truefalse/multi) */
    public function getOptionsArray(): array {
        $decoded = json_decode($this->getOptions(), true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Type-specific solution as an array (multi/number/text); {} when empty/unset.
     *
     * The option IDs of a multiple-answer key always come back as strings: older
     * questions could have an ID made only of digits (e.g. "8423"), which PHP turned
     * into an integer when it collected the IDs as array keys, so the stored key holds
     * 8423. Clients compare IDs as strings and would not recognise that option.
     */
    public function getAnswerKeyArray(): array {
        $decoded = json_decode((string)$this->getAnswerKey(), true);
        if (!is_array($decoded)) {
            return [];
        }
        if (isset($decoded['correct']) && is_array($decoded['correct'])) {
            $decoded['correct'] = self::idList($decoded['correct']);
        }
        // The moderation state (hidden answers, AI check) lives in the same
        // column but is never part of the solution: every public view reads
        // the key through here, so hidden answer texts cannot leak with it.
        unset($decoded[self::MOD_KEY]);
        return $decoded;
    }

    /** Question types whose quiz answer can earn partial credit. */
    public const PARTIAL_TYPES = ['multi', 'rank', 'match'];

    /**
     * Quiz switch "Partial credit": a partly right answer earns its share of the
     * points. Stored as "partial": true in the answer key, so it reaches
     * participants only with the solution at the reveal.
     */
    public function hasPartialCredit(): bool {
        return in_array($this->getType(), self::PARTIAL_TYPES, true)
            && ($this->getAnswerKeyArray()['partial'] ?? false) === true;
    }

    /** Sub-key of answer_key that holds the moderation state (ModerationService). */
    public const MOD_KEY = 'mod';

    /**
     * Moderation state of the answers (hidden, held back, AI check), see
     * ModerationService; [] when there is none.
     */
    public function getModeration(): array {
        $decoded = json_decode((string)$this->getAnswerKey(), true);
        $mod = is_array($decoded) ? ($decoded[self::MOD_KEY] ?? null) : null;
        return is_array($mod) ? $mod : [];
    }

    /** Replace the moderation state, keeping the solution; [] removes it. */
    public function setModeration(array $mod): void {
        $decoded = json_decode((string)$this->getAnswerKey(), true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        if ($mod === []) {
            unset($decoded[self::MOD_KEY]);
        } else {
            $decoded[self::MOD_KEY] = $mod;
        }
        $this->setAnswerKey($decoded === [] ? null : (string)json_encode($decoded, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Set the solution (JSON object or null) and keep the moderation state:
     * grading and editing a question rewrite the key, the hidden answers stay hidden.
     */
    public function setSolutionKeepingModeration(?string $answerKey): void {
        $mod = $this->getModeration();
        $this->setAnswerKey($answerKey);
        if ($mod !== []) {
            $this->setModeration($mod);
        }
    }

    /**
     * A list of option IDs with integers read back as strings (see getAnswerKeyArray);
     * anything that is neither string nor integer is dropped.
     *
     * @return list<string>
     */
    public static function idList(array $ids): array {
        $out = [];
        foreach ($ids as $id) {
            if (is_int($id)) {
                $out[] = (string)$id;
            } elseif (is_string($id)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Matching (only for type 'match'); like the scale it lives in the options JSON:
     * the items on the left (fixed order), the targets on the right (the client shuffles
     * them). The solution is NOT stored here but in answerKey — otherwise it would
     * already be on every phone before the reveal.
     *
     * @return array{items:list<array{id:string,label:string}>, targets:list<array{id:string,label:string}>}
     */
    public function getMatchConfig(): array {
        $d = json_decode($this->getOptions(), true);
        $d = is_array($d) ? $d : [];
        $clean = static function (mixed $list): array {
            $out = [];
            foreach ((array)$list as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $out[] = ['id' => (string)($entry['id'] ?? ''), 'label' => (string)($entry['label'] ?? '')];
            }
            return $out;
        };
        return ['items' => $clean($d['items'] ?? []), 'targets' => $clean($d['targets'] ?? [])];
    }

    /** A slide shows content between questions and takes no answers. */
    public function isSlide(): bool {
        return $this->getType() === 'slide';
    }

    /** The text of a slide (options JSON {"text": …}); '' for other types. */
    public function getSlideText(): string {
        if (!$this->isSlide()) {
            return '';
        }
        $d = json_decode($this->getOptions(), true);
        return is_array($d) && is_string($d['text'] ?? null) ? $d['text'] : '';
    }

    /** Scale config (only for type 'scale'); also lives in the options JSON.
     *  mode 'single' (1..X, histogram) or 'spectrum' (0..X per aspect, radar). */
    public function getScaleConfig(): array {
        $d = json_decode($this->getOptions(), true);
        if (!is_array($d)) {
            $d = [];
        }
        $mode = $d['mode'] ?? 'single';
        if (!in_array($mode, ['single', 'spectrum', 'compass'], true)) {
            $mode = 'single';
        }
        $cfg = [
            'mode' => $mode,
            'min' => (int)($d['min'] ?? ($mode === 'spectrum' ? 0 : 1)),
            'max' => (int)($d['max'] ?? 5),
            'minLabel' => (string)($d['minLabel'] ?? ''),
            'maxLabel' => (string)($d['maxLabel'] ?? ''),
        ];
        if ($mode === 'spectrum') {
            $aspects = [];
            foreach ((array)($d['aspects'] ?? []) as $a) {
                if (!is_array($a)) {
                    continue;
                }
                $aspects[] = [
                    'id' => (string)($a['id'] ?? ''),
                    'label' => (string)($a['label'] ?? ''),
                    'poleLow' => (string)($a['poleLow'] ?? ''),
                    'poleHigh' => (string)($a['poleHigh'] ?? ''),
                ];
            }
            $cfg['aspects'] = $aspects;
        }
        if ($mode === 'compass') {
            $range = (int)($d['range'] ?? 5);
            $ax = static function ($a): array {
                $a = is_array($a) ? $a : [];
                return [
                    'title' => (string)($a['title'] ?? ''),
                    'poleLow' => (string)($a['poleLow'] ?? ''),
                    'poleHigh' => (string)($a['poleHigh'] ?? ''),
                ];
            };
            $corners = [];
            foreach ((array)($d['cornerLabels'] ?? []) as $c) {
                $corners[] = (string)$c;
            }
            $cfg['range'] = $range;
            $cfg['min'] = -$range;
            $cfg['max'] = $range;
            $cfg['axisX'] = $ax($d['axisX'] ?? []);
            $cfg['axisY'] = $ax($d['axisY'] ?? []);
            $cfg['cornerLabels'] = $corners;
            $cfg['heatmapThreshold'] = (int)($d['heatmapThreshold'] ?? 45);
        }
        return $cfg;
    }

    /**
     * Note: correctOption, answerKey and explanation are NOT included — the
     * correct answer and why it is correct must not reach participants before
     * the reveal. Moderator views attach it explicitly
     * via DeckService::ownerPoll().
     */
    public function jsonSerialize(): array {
        $isScale = $this->getType() === 'scale';
        $isMatch = $this->getType() === 'match';
        return [
            'id' => $this->getId(),
            'roomId' => $this->getRoomId(),
            'type' => $this->getType(),
            'question' => $this->getQuestion(),
            // Scale and matching use the options JSON differently from an
            // option list — they come out through their own field.
            'options' => ($isScale || $isMatch || $this->isSlide()) ? [] : $this->getOptionsArray(),
            'scale' => $isScale ? $this->getScaleConfig() : null,
            'match' => $isMatch ? $this->getMatchConfig() : null,
            'slide' => $this->isSlide() ? ['text' => $this->getSlideText()] : null,
            'maxWords' => $this->getMaxWords(),
            // Only the file name (= cache buster); the client builds the URL.
            'image' => $this->imageOrEmpty(),
            'status' => $this->getStatus(),
            'position' => $this->getPosition(),
            'timeLimit' => $this->getTimeLimit(),
            'startedAt' => $this->getStartedAt(),
            'createdAt' => $this->getCreatedAt(),
        ];
    }
}
