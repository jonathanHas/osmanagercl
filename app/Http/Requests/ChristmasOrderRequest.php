<?php

namespace App\Http\Requests;

use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A Christmas order from its form: the customer, when they collect, whether
 * they have paid, and lines of fruit, veg and cheese each with a quantity and
 * a unit.
 */
class ChristmasOrderRequest extends FormRequest
{
    private const ITEM_KEYS = ['id', 'product_code', 'product_name', 'description', 'quantity', 'unit', 'unit_price', 'section', 'notes'];

    public function authorize(): bool
    {
        // The route group already applies permission:customer-requests.manage.
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'customer_name' => ['required', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'required_if:contact_method,whatsapp,text', 'string', 'max:40'],
            'customer_email' => ['nullable', 'required_if:contact_method,email', 'email', 'max:160'],
            'contact_method' => ['nullable', Rule::in(CustomerRequest::CONTACT_METHODS)],
            // A sample hamper has no customer and no collection day.
            'wanted_on' => [$this->isSample() ? 'nullable' : 'required', 'date'],
            'collection_slot' => ['nullable', 'string', 'max:40'],
            'payment_status' => ['nullable', Rule::in(array_keys(CustomerRequest::PAYMENT_LABELS))],
            'notes' => ['nullable', 'string', 'max:2000'],
            // A hamper order: how many, and what each should come to.
            'hamper_count' => [$this->isHamper() ? 'required' : 'nullable', 'integer', 'min:1', 'max:500'],
            'hamper_budget' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            // A hamper can be ordered on its description alone; any other order needs a line.
            'items' => $this->isHamper() ? ['nullable', 'array', 'max:150'] : ['required', 'array', 'min:1', 'max:150'],
            'items.*.id' => ['nullable', 'integer', 'exists:App\Models\CustomerRequestItem,id'],
            'items.*.product_code' => ['nullable', 'string', 'max:64'],
            'items.*.product_name' => ['nullable', 'string', 'max:255'],
            'items.*.description' => ['required_without:items.*.product_code', 'nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:9999'],
            'items.*.unit' => ['required', Rule::in(CustomerRequestItem::CHRISTMAS_UNITS)],
            // What one of a typed line comes to; only a hamper keeps it, and only for a line with no till product.
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            // Not `hamper`: that line is the service's own.
            'items.*.section' => ['nullable', Rule::in([
                CustomerRequestItem::SECTION_VEG,
                CustomerRequestItem::SECTION_FRUIT,
                CustomerRequestItem::SECTION_CHEESE,
                CustomerRequestItem::SECTION_OTHER,
            ])],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'customer_name.required' => $this->isSample() ? 'Give the sample hamper a name.' : 'A customer name is required.',
            'customer_phone.required_if' => 'A phone number is needed to contact them by WhatsApp or text.',
            'customer_email.required_if' => 'An email address is needed to contact them by email.',
            'customer_email.email' => 'That email address does not look right.',
            'wanted_on.required' => 'Choose the day they will collect.',
            'hamper_count.required' => 'Say how many hampers.',
            'hamper_count.min' => 'Say how many hampers.',
            'hamper_budget.numeric' => 'The budget should be an amount in euro.',
            'items.required' => 'Put a quantity beside at least one item before saving.',
            'items.min' => 'Put a quantity beside at least one item before saving.',
            'items.max' => 'An order cannot have more than 150 lines.',
            'items.*.description.required_without' => 'Line :position needs a product or description.',
            'items.*.quantity.required' => 'Line :position needs a quantity.',
            'items.*.quantity.numeric' => 'Line :position has an invalid quantity.',
            'items.*.quantity.gt' => 'Line :position must have a quantity greater than 0.',
            'items.*.quantity.max' => 'Line :position has a quantity that is too large.',
            'items.*.unit.required' => 'Line :position needs a unit.',
            'items.*.unit.in' => 'Line :position has an invalid unit.',
            'items.*.unit_price.numeric' => 'Line :position has a price that is not an amount in euro.',
            'items.*.unit_price.max' => 'Line :position has a price that is too large.',
            'items.*.id.exists' => 'Line :position no longer exists. Reload the page and try again.',
        ];
    }

    /** Posted from the hamper form, or an edit of an order that is already one; a sample hamper always is. */
    public function isHamper(): bool
    {
        return $this->isSample() || $this->boolean('hamper') || (bool) $this->route('order')?->isHamperOrder();
    }

    /** The sample hamper screens post here too: a name and contents, nothing about a customer. */
    public function isSample(): bool
    {
        return $this->routeIs('customer-requests.christmas.samples.*');
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('hamper_budget'))) {
            $this->merge(['hamper_budget' => str_replace(['€', ','], ['', '.'], trim($this->input('hamper_budget')))]);
        }

        if ($this->isSample()) {
            $this->merge(['hamper_count' => 1]);
        }

        $items = $this->input('items');

        if (is_array($items)) {
            $this->merge([
                'items' => collect($items)
                    ->map(fn ($item) => Arr::only((array) $item, self::ITEM_KEYS))
                    // "1,5" is how a decimal is typed on most keyboards here.
                    ->map(fn (array $item) => isset($item['quantity']) && is_string($item['quantity'])
                        ? ['quantity' => str_replace(',', '.', trim($item['quantity']))] + $item
                        : $item)
                    ->map(function (array $item) {
                        if (is_string($item['unit_price'] ?? null)) {
                            $price = str_replace(['€', ','], ['', '.'], trim($item['unit_price']));
                            $item['unit_price'] = $price === '' ? null : $price;
                        }

                        return $item;
                    })
                    ->values()
                    ->all(),
            ]);
        }
    }

    /**
     * On update, every line id must belong to the order being edited.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            /** @var CustomerRequest|null $order */
            $order = $this->route('order');

            foreach ((array) $this->input('items', []) as $index => $item) {
                $id = $item['id'] ?? null;
                if ($id === null || $id === '') {
                    continue;
                }

                if ($order === null || ! $order->items()->whereKey((int) $id)->exists()) {
                    $validator->errors()->add("items.{$index}.id", 'Line '.($index + 1).' does not belong to this order.');
                }
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function orderPayload(): array
    {
        $data = Arr::only($this->validated(), [
            'customer_name', 'customer_phone', 'customer_email', 'contact_method', 'wanted_on', 'notes',
        ]);

        if ($this->isSample()) {
            return [
                'customer_name' => $data['customer_name'],
                'notes' => $data['notes'] ?? null,
                'hamper_count' => 1,
                'hamper_budget' => $this->validated('hamper_budget'),
            ];
        }

        // Always present, so clearing the slot on an edit clears it in the order.
        $data['collection_slot'] = $this->validated('collection_slot');
        $data['payment_status'] = $this->validated('payment_status') ?: CustomerRequest::PAYMENT_UNPAID;

        if ($this->isHamper()) {
            $data['hamper_count'] = (int) $this->validated('hamper_count');
            $data['hamper_budget'] = $this->validated('hamper_budget');
        }

        return $data;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function itemsPayload(): array
    {
        return array_values(array_map(
            // A price is only ever kept by a hamper (see ChristmasOrderService::hamperLines()).
            fn (array $item) => Arr::except($item, $this->isHamper() ? [] : ['unit_price']) + ['section' => null],
            $this->validated()['items'] ?? []
        ));
    }
}
