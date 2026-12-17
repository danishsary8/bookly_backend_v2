<?php

namespace App\Services\Assistant;

use App\Models\Customer;

interface AssistantEngine
{
    /**
     * $context is what the previous answer returned (`context`), sent back by the client: it lets follow-ups such as
     * "cheaper ones" refine the last book search. It is untrusted and cleaned before use.
     *
     * @param  array<string, mixed>  $context
     * @return array{intent: string, text: string, link: ?string, books: array, handoff: bool, context: ?array, suggestions: list<string>, notice: ?string}
     */
    public function answer(string $question, ?Customer $customer, array $context = []): array;
}
