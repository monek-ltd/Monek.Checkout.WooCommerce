<?php

/**
 * In-memory stand-in for WC_Order covering the methods the webhook handler uses.
 */
final class FakeOrder
{
    public array $meta = [];
    public array $notes = [];
    public int $saves = 0;

    public function __construct(
        private int $id,
        private string $status = 'pending',
        private string $total = '10.00',
        private string $currency = 'GBP'
    ) {
    }

    public function get_id(): int
    {
        return $this->id;
    }

    public function get_status(): string
    {
        return $this->status;
    }

    public function set_status_directly(string $status): void
    {
        $this->status = $status;
    }

    public function update_status(string $status, string $note = ''): void
    {
        $this->status = $status;
        if ($note !== '') {
            $this->notes[] = $note;
        }
    }

    public function get_total(): string
    {
        return $this->total;
    }

    public function get_currency(): string
    {
        return $this->currency;
    }

    public function get_meta(string $key, bool $single = true)
    {
        return $this->meta[$key] ?? '';
    }

    public function update_meta_data(string $key, $value): void
    {
        $this->meta[$key] = $value;
    }

    public function add_order_note(string $note): void
    {
        $this->notes[] = $note;
    }

    public function save(): int
    {
        $this->saves++;

        return $this->id;
    }
}
