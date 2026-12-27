<?php

namespace App\Services\DahuaDiscovery;

use App\Services\DahuaCgi\SnapEvent;

final readonly class ChannelRules
{
    /** @param list<Rule> $items */
    public function __construct(public DiscoveryStatus $status, public array $items = []) {}

    /**
     * Offline contract check for HTTP API 3.26 §9.6.3. Not a source of hardware RuleIDs.
     * Keep out of live discovery until a non-empty response is observed.
     */
    public static function fromDocumentedConfig(int $channel, #[\SensitiveParameter] string $body): self
    {
        $fields = DiscoveryText::fields($body);
        if ($fields instanceof DiscoveryStatus) {
            return new self($fields);
        }
        $groups = [];
        foreach ($fields as $key => $value) {
            if (preg_match('/\Atable\.VideoAnalyseRule\[(0|[1-9]\d{0,3})\]\[(0|[1-9]\d{0,3})\]\.(Type|Name|Enable)\z/', (string) $key, $matches)
                && (int) $matches[1] + 1 === $channel) {
                $groups[(int) $matches[2]][$matches[3]] = $value;
            }
        }
        $rules = [];
        foreach ($groups as $index => $group) {
            $type = $group['Type'] ?? '';
            if (! in_array($type, SnapEvent::CODES, true)) {
                continue;
            }
            $enabled = match ($group['Enable'] ?? '') {
                'true' => true,
                'false' => false,
                default => null,
            };
            $rules[] = new Rule($channel, $index, $type, DiscoveryText::label($group['Name'] ?? ''), $enabled);
        }

        return new self($rules === [] ? DiscoveryStatus::Unknown : DiscoveryStatus::Ok, $rules);
    }

    public function message(): string
    {
        return match ($this->status) {
            DiscoveryStatus::Unsupported => 'Получение IVS-правил не поддерживается.',
            DiscoveryStatus::Unknown => 'Устройство не подтвердило список IVS-правил.',
            default => $this->status->message(),
        };
    }
}
