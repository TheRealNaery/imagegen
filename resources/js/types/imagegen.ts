/** An amount of money: the exact USD value (9 decimals) and how it is shown (4 decimals). */
export type Money = {
    usd: string;
    display: string;
};

export type CreditsSummary = {
    balance: Money;
    held: Money;
    available: Money;
};

export type GenerationStatus =
    | 'pending'
    | 'queued'
    | 'processing'
    | 'succeeded'
    | 'failed';

export type TokenUsage = {
    input_text_tokens: number;
    input_image_tokens: number;
    output_tokens: number;
    reasoning_tokens: number;
};

export type Rates = Record<keyof TokenUsage, string>;

export type Generation = {
    id: string;
    status: GenerationStatus;
    status_label: string;
    in_flight: boolean;
    prompt: string;
    size: string;
    size_label: string;
    quality: string;
    quality_label: string;
    reference_images: string[];
    estimate: { min: Money; max: Money };
    charge: Money | null;
    usage: TokenUsage | null;
    image_url: string | null;
    image_expired: boolean;
    image_url_expires_at: string | null;
    error_code: string | null;
    error_message: string | null;
    created_at: string;
    completed_at: string | null;
};

export type Estimate = {
    min: Money;
    max: Money;
    tokens: { min: TokenUsage; max: TokenUsage };
    rates: Rates;
    available: Money;
    affordable: boolean;
};

export type CreditTransaction = {
    id: number;
    type: 'purchase' | 'charge';
    amount: Money;
    balance_after: Money;
    description: string;
    created_at: string;
};

export type Option<T = string> = { value: T; label: string };

/** A Laravel paginator wrapped by an API resource collection. */
export type Paginated<T> = {
    data: T[];
    links: {
        first: string | null;
        last: string | null;
        prev: string | null;
        next: string | null;
    };
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
};
