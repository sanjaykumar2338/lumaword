export type User = {
    id: number;
    name: string;
    email: string;
    is_admin: boolean;
    created_at: string;
};

export type ResourceResponse<T> = {
    data: T;
    message?: string;
};

export type MessageResponse = {
    message: string;
};

export type Membership = {
    plan: 'free' | 'premium';
    status: string;
    renews_or_ends_at: string | null;
    on_grace_period: boolean;
    billing_enabled: boolean;
};

export type UsageSummary = {
    plan: 'free' | 'premium';
    period_start: string;
    resets_at: string;
    features: Record<string, { used: number; limit: number; remaining: number }>;
};

export type Entitlements = { membership: Membership; usage: UsageSummary };

export type AdminSeriesPoint = { date: string; count: number };

export type AdminUser = {
    id: number;
    name: string;
    email: string;
    is_admin: boolean;
    created_at: string;
    membership: 'free' | 'premium';
    subscription_status: string;
    subscription_ends_at: string | null;
    last_activity_at: string | null;
    usage: {
        sermons: number;
        bible_studies: number;
        devotionals: number;
        ai_requests: number;
        ai_requests_this_month: number;
        estimated_ai_cost_micros: number;
    };
};

export type AdminUserDetail = AdminUser & {
    subscriptions: Array<{
        status: string;
        stripe_id: string;
        stripe_price: string | null;
        trial_ends_at: string | null;
        ends_at: string | null;
        created_at: string;
    }>;
    usage_by_feature: Record<string, { requests: number; failed_requests: number; estimated_cost_micros: number }>;
};

export type AdminDashboard = {
    generated_at: string;
    metrics: Record<string, number>;
    registrations: { last_7_days: AdminSeriesPoint[]; last_30_days: AdminSeriesPoint[] };
    activity: { last_7_days: AdminSeriesPoint[]; last_30_days: AdminSeriesPoint[] };
    subscriptions: {
        counts: { active: number; trialing: number; past_due: number; canceled: number; free_users: number };
        recent: Array<{
            id: number;
            user: { id: number; name: string; email: string };
            status: string;
            stripe_id: string;
            stripe_price: string | null;
            trial_ends_at: string | null;
            ends_at: string | null;
            created_at: string;
        }>;
    };
    ai_usage: {
        requests_today: number;
        requests_this_month: number;
        failed_requests_this_month: number;
        estimated_cost_micros_this_month: number;
        by_feature: Record<string, { requests: number; failed_requests: number; estimated_cost_micros: number }>;
        quota_utilization: Record<string, { used: number; available: number; percent: number }>;
        monthly_trends: Array<{ month: string; requests: number; failed_requests: number; estimated_cost_micros: number }>;
    };
};

export type SermonProcessingStatus = 'submitted' | 'awaiting_transcript' | 'retrieving_transcript' | 'transcribing' | 'transcript_ready' | 'queued' | 'analyzing' | 'completed' | 'failed';

export type YoutubeConnectionStatus = {
    configured: boolean;
    caption_ai_processing_enabled: boolean;
    connected: boolean;
    channel: { id: string; title: string } | null;
};

export type SermonNote = {
    id: number;
    summary: string;
    main_idea: string;
    outline: Array<{ heading: string; details: string }>;
    key_points: string[];
    scripture_references: Array<{ reference: string; explicitly_mentioned: boolean; verification_status: 'verified' | 'unverified'; context: string; transcript_excerpt: string }>;
    themes: string[];
    applications: string[];
    discussion_questions: string[];
    ai: { provider: string; model: string; prompt_version: string };
};

export type Sermon = {
    id: number;
    title: string;
    source_type: 'url' | 'transcript' | 'upload';
    source_url: string | null;
    source_provider: string | null;
    provider_video_id: string | null;
    processing_status: SermonProcessingStatus;
    processing_error: string | null;
    transcript?: string | null;
    has_transcript: boolean;
    transcript_source: 'none' | 'pasted' | 'provider' | 'upload';
    transcript_language: string | null;
    duration_seconds: number | null;
    processing_started_at: string | null;
    processed_at: string | null;
    notes?: SermonNote | null;
    created_at: string;
    updated_at: string;
};

export type PaginatedResponse<T> = {
    data: T[];
    links: { first: string | null; last: string | null; prev: string | null; next: string | null };
    meta: { current_page: number; last_page: number; per_page: number; total: number };
};

export type SermonConversation = {
    id: number;
    sermon_id: number;
    title: string | null;
    message_count?: number;
    created_at: string;
    updated_at: string;
};

export type SermonMessage = {
    id: number;
    role: 'user' | 'assistant';
    content: string;
    sources: Array<{ section: string; excerpt: string }>;
    status: 'pending' | 'completed' | 'failed';
    client_request_id: string | null;
    created_at: string;
};

export type Devotional = {
    id: number | null;
    sermon_id?: number | null;
    source_type: 'daily' | 'passage' | 'sermon';
    title: string;
    scripture_key: string;
    scripture_reference: string;
    translation: string;
    scripture_text: string;
    reflection: string;
    application: string;
    prayer: string;
    is_ai_generated: boolean;
    generated_at: string | null;
    created_at?: string;
};

export type ScriptureOption = {
    key: string;
    reference: string;
    translation: string;
    book: string;
    chapter: number;
    verse_start: number;
    verse_end: number;
};

export type BibleStudyDepth = 'quick_read' | 'go_deeper' | 'study_in_depth';

export type BibleStudyContent = {
    title: string;
    overview: string;
    passage_context: string;
    book_introduction: {
        authorship: string;
        audience: string;
        purpose: string;
        major_themes: string[];
        biblical_narrative: string;
        scholarly_uncertainties: string[];
    };
    historical_context: Array<{ detail: string; certainty: 'established' | 'likely' | 'debated' }>;
    word_studies: Array<{
        term: string;
        language: 'Hebrew' | 'Aramaic' | 'Greek';
        transliteration: string;
        pronunciation: string;
        contextual_meaning: string;
        possible_translations: string[];
        translation_significance: string;
        caution: string;
    }>;
    book_outline: Array<{ heading: string; range: string; summary: string; contains_passage: boolean }>;
    literary_context: { genre: string; structure: string[]; observations: string[] };
    themes: Array<{ theme: string; explanation: string }>;
    cross_references: Array<{ reference: string; connection: string }>;
    study_questions: string[];
    application: {
        practical_reflections: string[];
        prayer_prompts: string[];
        journaling_questions: string[];
        group_discussion_topics: string[];
    };
};

export type BibleStudy = {
    id: number;
    title: string;
    scripture_key: string;
    scripture_reference: string;
    translation: string;
    scripture_text: string;
    depth: BibleStudyDepth;
    depth_label: string;
    content: BibleStudyContent;
    personal_notes: string | null;
    ai: { provider: string; model: string; prompt_version: string };
    generated_at: string;
    updated_at: string;
};

export type BibleTranslation = {
    abbreviation: string;
    name: string;
    edition: string;
    license: string;
    availability: 'free' | 'licensed';
    source_url: string;
    copyright_url: string;
};

export type BibleBook = { id: string; name: string; chapter_count: number };
export type BibleChapter = { number: number; verse_count: number };
export type BibleVerse = { number: number; text: string; reference: string };
export type BiblePassage = {
    translation: BibleTranslation;
    book: { id: string; name: string };
    chapter: number;
    verse_start: number;
    verse_end: number;
    verses: BibleVerse[];
};
export type BibleSearchResult = BibleVerse & {
    translation: BibleTranslation;
    book: { id: string; name: string };
    chapter: number;
};

export type ReadingPlanDay = {
    id: number;
    day_number: number;
    title: string;
    scripture_key: string;
    scripture_reference: string;
    translation: string;
    scripture_text: string;
};

export type ReadingPlanEnrollmentSummary = {
    id: number;
    started_at: string;
    completed_at: string | null;
    completed_day_ids: number[];
};

export type ReadingPlan = {
    id: number;
    slug: string;
    title: string;
    description: string;
    duration_days: number;
    days: ReadingPlanDay[];
    enrollment: ReadingPlanEnrollmentSummary | null;
};

export type UserReadingPlan = {
    id: number;
    started_at: string;
    completed_at: string | null;
    completed_days: number;
    completed_day_ids: number[];
    plan: ReadingPlan;
};

export type DailyActivitySummary = {
    current_streak: number;
    longest_streak: number;
    total_active_days: number;
    timezone: string;
    last_seven_days: Array<{
        date: string;
        label: string;
        active: boolean;
        is_today: boolean;
    }>;
};

export type TimezoneOption = {
    value: string;
    label: string;
};

export type DevotionalReminderPreference = {
    enabled: boolean;
    reminder_time: string;
    timezone: string;
    timezone_configured: boolean;
    timezone_options: TimezoneOption[];
    push_supported: boolean;
    vapid_public_key: string | null;
    subscription_count: number;
};
