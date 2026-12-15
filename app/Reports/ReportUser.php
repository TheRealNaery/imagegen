<?php

namespace App\Reports;

/** Who a line of the admin report belongs to. */
final readonly class ReportUser
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
    ) {}

    /** @return array{id: int, name: string, email: string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'email' => $this->email];
    }
}
