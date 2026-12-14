<?php

namespace Tests\Feature\Platform;

use App\Models\Book;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KhmerValidationMessagesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every rule the customer endpoints use, with a value that breaks it. Without a Khmer line the message falls
     * back to Laravel's English sentence ("The ការវាយតម្លៃ field must be between 1 and 5.").
     */
    public static function rules(): array
    {
        return [
            'integer' => [['rating' => 3.5], ['rating' => 'integer']],
            'boolean' => [['flag' => 'maybe'], ['flag' => 'boolean']],
            'between' => [['rating' => 9], ['rating' => 'integer|between:1,5']],
            'array' => [['items' => 'x'], ['items' => 'array']],
            'exists' => [['book_variant_id' => 999999], ['book_variant_id' => 'exists:book_variants,id']],
            'url' => [['link' => 'not a link'], ['link' => 'url']],
            'present' => [[], ['note' => 'present']],
            'gte' => [['quantity' => 1, 'max' => 5], ['quantity' => 'numeric|gte:max']],
            'required_with' => [['password' => 'x'], ['current_password' => 'required_with:password']],
            'required_if' => [['method' => 'khqr'], ['phone' => 'required_if:method,khqr']],
            'digits' => [['code' => '12'], ['code' => 'digits:6']],
            'max.string' => [['name' => str_repeat('a', 300)], ['name' => 'string|max:255']],
        ];
    }

    #[DataProvider('rules')]
    public function test_each_customer_rule_has_a_khmer_message(array $data, array $rules): void
    {
        app()->setLocale('km');

        $message = Validator::make($data, $rules)->errors()->first();

        $this->assertNotSame('', $message);
        $this->assertDoesNotMatchRegularExpression('/\b(The|field|must|selected)\b/', $message, $message);
        $this->assertMatchesRegularExpression('/\p{Khmer}/u', $message);
    }

    public function test_a_review_with_a_wrong_rating_answers_in_khmer(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => now(), 'locale' => 'km']);
        $book = Book::factory()->create();

        $this->withToken($customer->createToken('t', ['customer'])->plainTextToken)
            ->withHeaders(['Accept-Language' => 'km'])
            ->postJson("/api/v1/books/{$book->id}/reviews", ['rating' => 9, 'body' => 'Good'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rating')
            ->assertJsonMissingPath('errors.rating.1')
            ->assertDontSee('must be between', false);
    }
}
