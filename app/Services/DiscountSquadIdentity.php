<?php

namespace App\Services;

/**
 * Business identity is HR NISJ, not a login account. The UI ID is opaque
 * and is never written into a users FK.
 */
final readonly class DiscountSquadIdentity
{
    public function __construct(
        public string $squadId,
        public string $nisj,
        public string $name,
        public ?string $userId,
    ) {
    }

    public static function key(?string $nisj): string
    {
        return mb_strtolower(trim((string) $nisj), 'UTF-8');
    }

    public function displayId(): string
    {
        return $this->userId ?? ('squad:' . $this->squadId);
    }

    public function snapshotName(): string
    {
        // Existing sales and usage names are VARCHAR(120).
        return mb_substr($this->name, 0, 120, 'UTF-8');
    }

    public function lookupPayload(): array
    {
        return [
            'id' => $this->displayId(),
            'user_id' => $this->userId,
            'nisj' => $this->nisj,
            'name' => $this->name,
            // Retain legacy JSON keys without exposing HR contact/login data.
            'username' => '',
            'email' => '',
        ];
    }
}
