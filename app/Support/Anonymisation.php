<?php

namespace App\Support;

use App\Console\Commands\Anonymise;

/**
 * Which tables hold somebody's personal data, and what to do with each —
 * §10.4's "staging never holds unmasked production data".
 *
 * ## Why this is an explicit list of every table
 *
 * The plan asked for an anonymising export **before Phase 3 shipped**, and
 * it did not get written. What makes that dangerous is not the missing
 * command: it is that `test.rihla.mv` auto-deploys from `main` and is
 * reachable on the public internet, so the first time somebody restores a
 * production backup onto it to reproduce a bug, real passport numbers are
 * on a public host.
 *
 * So every table in the schema appears here, classified. Not the ones
 * somebody remembered — **all of them**, checked against the live schema at
 * runtime. {@see Anonymise} refuses to run at all
 * when the two disagree.
 *
 * That is the whole design. A scrubber built from a list of tables somebody
 * thought of is a scrubber that silently misses the table added last
 * Tuesday, and it misses it in the direction where real data survives on a
 * public server. Failing loudly on an unknown table is the only behaviour
 * that degrades safely.
 */
final class Anonymisation
{
    /**
     * Columns replaced with generated stand-ins, per table.
     *
     * The strategy names are read by {@see Anonymise}:
     *
     * - `name`    — "Placeholder Person 41"
     * - `email`   — "person41@example.invalid" (a reserved TLD, so a stray
     *               send cannot reach a real inbox)
     * - `phone`   — a 7-digit number in a range the Maldives does not issue
     * - `text`    — "Placeholder text, scrubbed for the test server."
     * - `token`   — 64 random hex characters, so old links stop working
     * - `gone`    — "(file deleted)", for a file pointer that cannot be null
     * - `slug`    — "placeholder-41", unique per row, for a URL minted
     *               from a name the same row scrubs
     * - `null`    — emptied outright, which the column must allow
     *
     * @var array<string, array<string, string>>
     */
    public const SCRUB = [
        'customers' => [
            'name' => 'name', 'email' => 'email', 'phone' => 'phone',
            'national_id' => 'name', 'address' => 'text', 'island_id' => 'null', 'notes' => 'text',
            // The portal password's hash (Phase 3h): nothing to sign in with on a test server.
            'portal_password' => 'null',
        ],
        'travellers' => [
            'full_name' => 'name', 'passport_number' => 'name',
            'medical_notes' => 'null', 'emergency_contact_name' => 'name',
            'emergency_contact_phone' => 'phone',
            // A birth date and a passport's expiry and issuer identify a
            // person as surely as the number does (site audit).
            'date_of_birth' => 'null', 'passport_expiry' => 'null', 'passport_issuing_country' => 'null',
            'national_id' => 'null', 'identity_mismatches' => 'null',
            // The head of a family's own number (families, batch C).
            'phone' => 'phone',
            // Where they live narrows a person down (Phase 3d).
            'island_id' => 'null',
        ],
        'people' => ['name' => 'name', 'bio' => 'text'],
        // A partner is a real guesthouse owner, and their record holds the
        // phone number Rihla actually rings, their WhatsApp, and what was
        // agreed with them commercially — §15.4. None of it belongs on a
        // public test server. The rate and the percentage stay: they are
        // what makes the test data behave like the real thing, and neither
        // identifies anybody on its own.
        'partners' => [
            'name' => 'name', 'contact_name' => 'name', 'email' => 'email',
            'phone' => 'phone', 'whatsapp' => 'phone',
            'allotment_notes' => 'text', 'contract_notes' => 'text',
            // The storefront slug is minted from the real name, so it
            // would carry the business straight through the scrub above.
            'slug' => 'slug',
            // §16.5: why Rihla verified, refused or suspended a host is a
            // judgement about a named business owner.
            'registration_document_path' => 'null',
            'verification_note' => 'text', 'suspended_reason' => 'text',
            // §16 Phase 16: where the owner's money goes. The number is
            // cleared, not replaced — a stand-in account would look like
            // somewhere a payout could be sent.
            'payout_account_name' => 'name', 'payout_account_number' => 'null',
            // An Umrah company's own details (companies plan, Phase 2c): its
            // street address and the account pilgrims pay into.
            'address' => 'text', 'bank_account_name' => 'name', 'bank_accounts' => 'null',
            // Its own bot's token (Phase 2d): a restored copy of production
            // must never be able to message a company's real staff.
            'telegram_bot_token' => 'null',
        ],
        // Every account, the administrators included. The password hash is
        // left alone rather than set to something known: nobody should be
        // able to sign in to the test server with a credential this command
        // minted. Make an account afterwards with `admin:create`.
        'users' => ['name' => 'name', 'email' => 'email', 'phone' => 'null', 'remember_token' => 'null', 'password' => 'hash'],
        'enquiries' => [
            'name' => 'name', 'phone' => 'phone', 'email' => 'email',
            'message' => 'text', 'next_action' => 'text', 'lost_reason' => 'text',
        ],
        'enquiry_notes' => ['body' => 'text'],
        'bookings' => ['notes' => 'text', 'cancellation_reason' => 'text'],
        // "Returning pilgrim, Aishath's mother" names somebody.
        'discounts' => ['reason' => 'text'],
        // A stay's free text is written by or about the guest — "we are on
        // honeymoon", "my mother uses a wheelchair", why a partner declined
        // them. The dates, the room and the money stay legible, because a
        // test server with no stays on it cannot be used to reproduce
        // anything about stays.
        'stays' => ['special_requests' => 'text', 'cancellation_reason' => 'text'],
        // A line on a stay's bill — §16.5. The amount is money and stays;
        // the description is typed by a host at the desk and can say
        // anything about the guest ("birthday cake for Aishath").
        'stay_charges' => ['description' => 'text'],
        // A guest's links into their own stay — §16.7. Only the hash is
        // stored; replaced so no link from the real site opens anything on
        // the test server. The address the link was first used from is a
        // person's.
        'stay_accesses' => ['token_hash' => 'token', 'first_used_ip' => 'null'],
        // An invitation to work for a host — §16.13. The address is a
        // person's and the token a credential.
        'host_invitations' => ['email' => 'email', 'token_hash' => 'token'],
        // A host's own page — §16.8. The words are a business's and stay;
        // the WhatsApp number and the social handles may well be the
        // owner's own, as the partner row's are.
        'host_pages' => ['whatsapp' => 'phone', 'instagram' => 'null', 'facebook' => 'null'],
        // An Umrah company's own website (companies plan, Phase 4a): the
        // same reasoning as a host's page.
        'company_sites' => ['whatsapp' => 'phone', 'instagram' => 'null', 'facebook' => 'null'],
        // Support access (companies plan, Phase 5c): a reason may name a
        // customer the company asked about.
        'support_grants' => ['reason' => 'text'],
        // A guest's review — §16.11. What they wrote is theirs, and a reply
        // or a reason for hiding may quote it or name them. Cleared rather
        // than replaced with a stand-in: a scrubbed review stays public,
        // and a public paragraph of placeholder text is worse than none.
        // The stars stay — a number identifies nobody.
        'reviews' => ['body' => 'null', 'host_reply' => 'null', 'hidden_reason' => 'null'],
        // §16 Phase 16: the link reads a host's calendar on another site —
        // a credential. Replaced with one that can never be fetched.
        'calendar_feeds' => ['url' => 'url'],
        // An invitation to review — the token is a credential.
        'review_invitations' => ['token_hash' => 'token'],
        // The conversation about a stay — §16.11. Private, so a stand-in
        // reads better than a blank; the column cannot be null anyway.
        'stay_messages' => ['body' => 'text'],
        // The guest register — §15.6. Names and government identifiers for
        // people who are not even Rihla's customers: one person books a
        // room for four, and the other three never agreed to anything.
        // `id_number` is encrypted in its column, and the stand-in written
        // here is plaintext — which reads back correctly because
        // App\Casts\EncryptedIdentifier tolerates both. A strict cast
        // would throw on every read after this command ran.
        // Transport (docs/TRANSPORT_PLAN.md): the booker's name and phone,
        // and each passenger's name. The ticket token opens nothing by
        // itself and is kept.
        'boat_bookings' => ['contact_name' => 'name', 'contact_phone' => 'phone', 'contact_email' => 'email'],
        'boat_tickets' => ['full_name' => 'name'],
        // Cargo and charter requests (T4): who asked, what they are sending,
        // and anything they or staff wrote about it.
        'transport_requests' => ['contact_name' => 'name', 'contact_phone' => 'phone', 'contact_email' => 'email', 'cargo_description' => 'text', 'notes' => 'text', 'quote_note' => 'text', 'cancelled_reason' => 'text'],
        'transport_request_events' => ['note' => 'text'],
        // Trips we were asked to plan (travel agency A1).
        'travel_requests' => ['contact_name' => 'name', 'contact_phone' => 'phone', 'contact_email' => 'email', 'notes' => 'text', 'cancelled_reason' => 'text'],
        'travel_quote_options' => ['details' => 'text'],
        'travel_request_events' => ['note' => 'text'],
        // The file it points at is deleted with the person, and the pointer
        // cannot be null.
        'travel_documents' => ['original_name' => 'text', 'path' => 'gone', 'label' => 'text'],
        'travel_visa_applications' => ['applicant_name' => 'name', 'decision_note' => 'text'],
        'stay_guests' => [
            'full_name' => 'name', 'id_number' => 'name', 'nationality' => 'name',
            'date_of_birth' => 'null',
        ],
        'payments' => [
            'payer_name' => 'name', 'payer_bank' => 'text', 'payer_reference' => 'text',
            'notes' => 'text', 'rejection_reason' => 'text',
            'slip_path' => 'null', 'slip_original_filename' => 'null', 'slip_checksum' => 'null',
            'slip_reading' => 'null',
        ],
        'documents' => ['notes' => 'text', 'rejection_reason' => 'text'],
        // `path` and `original_filename` are NOT NULL, so they take the
        // `gone` stand-in rather than `null` — setting them to null failed
        // the whole run on the first database that had a single document
        // in it, which is every real one.
        'document_versions' => ['path' => 'gone', 'original_filename' => 'gone', 'checksum' => 'null'],
        // What a reader proposed and staff accepted — the scan's words,
        // including the passport number and the name (batch B from Hijaz).
        'document_extractions' => ['fields' => 'null', 'confidence' => 'null', 'raw_text' => 'null', 'accepted_fields' => 'null', 'error' => 'null'],
        'incidents' => ['summary' => 'text', 'detail' => 'text', 'location' => 'text', 'resolution' => 'text'],
        'incident_notes' => ['body' => 'text'],
        'scholar_questions' => ['body' => 'text', 'answer' => 'text', 'declined_reason' => 'text'],
        'assistant_exchanges' => ['question' => 'text', 'answer' => 'text', 'reason' => 'text'],
        'crm_tasks' => ['subject' => 'text', 'detail' => 'text'],
        'customer_tags' => ['tag' => 'text'],
        'quotations' => ['includes' => 'text', 'excludes' => 'text', 'decline_reason' => 'text'],
        'visa_applications' => ['reference' => 'name', 'rejection_reason' => 'text', 'notes' => 'text'],
        'visa_application_events' => ['reason' => 'text'],
        // Why a departure was closed or cancelled can name a person.
        'departure_events' => ['reason' => 'text'],
        'nusuk_permits' => ['reference' => 'name', 'refusal_reason' => 'text', 'notes' => 'text'],
        'nusuk_permit_events' => ['reason' => 'text'],
        'operations_log_entries' => ['body' => 'text'],
        // §8.3. The flights themselves are timetable facts and stay; the
        // notes are free text somebody may have written a name into, and a
        // transfer's contact number is usually a driver's own phone.
        'departure_flights' => ['notes' => 'text'],
        'departure_transfers' => ['contact_phone' => 'phone', 'notes' => 'text'],
        // A coach on a departure — Hijaz's bus groups. Whoever is named at
        // its door has a phone number, and the note is free text.
        'bus_groups' => ['leader_name' => 'name', 'leader_phone' => 'phone', 'notes' => 'text'],
        // The people of a departure on one flight (companies plan, Phase
        // 3c). Its name and flights are timetable facts; the note is free text.
        'flight_groups' => ['notes' => 'text'],
        // Additional trips (Phase 3e). The trip's notes and a family's
        // booking notes are free text; the amounts are what makes test data
        // behave like the real thing.
        'departure_excursions' => ['notes' => 'text'],
        'excursion_bookings' => ['notes' => 'text'],
        // Accounts and the ledger (Phase 3f). An account's holder name and
        // number are a person's bank details; an entry's description and
        // who it was paid to or by are free text that may name somebody.
        'accounts' => ['account_name' => 'name', 'account_number' => 'null'],
        // The booking agreement (Phase 3h): who signed, their drawn signature,
        // and the device it came from. The wording is the company's own.
        'agreements' => ['signed_name' => 'name', 'signature' => 'null', 'signed_ip' => 'null', 'signed_user_agent' => 'null'],
        'ledger_entries' => ['description' => 'text', 'counterparty' => 'name', 'reference' => 'text', 'void_reason' => 'text'],
        'departure_checklist_items' => ['notes' => 'text'],
        'roll_call_marks' => ['note' => 'text'],
        // Site audit: thirteen of the names here did not exist — `title`
        // for `headline`, `note` for `reason`, a waiting-list `name` the
        // table never had — and the scrubber skipped an unknown column
        // without a word, so the real ones were never touched. It refuses
        // them now, and AnonymiseTest checks every name against the schema.
        'room_assignments' => [],
        'notices' => ['headline' => 'text', 'body' => 'text'],
        'notice_emails' => ['address' => 'email', 'last_error' => 'text'],
        'announcements' => ['headline' => 'text', 'body' => 'text'],
        'emergency_broadcasts' => ['headline' => 'text', 'body' => 'text'],
        'waitlist_entries' => ['notes' => 'text'],
        'settings' => [],
        // The tokens, so a link somebody was sent for a real booking does
        // not open a scrubbed one on a public host.
        'portal_accesses' => ['token_hash' => 'token', 'first_used_ip' => 'null'],
        'family_accesses' => ['token_hash' => 'token', 'label' => 'name'],
    ];

    /**
     * Emptied outright rather than scrubbed.
     *
     * Each of these is a record *of* something somebody did, and a scrubbed
     * one is worse than none: an audit log full of "Placeholder Person 41"
     * reads as evidence, and a session table is a live credential.
     *
     * @var list<string>
     */
    public const EMPTY_OUT = [
        'audit_logs',
        // The staff bot's bindings. A chat id is a person's Telegram
        // account and cannot be nulled; and a test server holding real
        // links would message real staff from a test bot. Emptied, so the
        // test server starts with nobody linked.
        'telegram_links',
        'telegram_link_codes',
        'telegram_updates',
        // The cache holds whatever was last put in it, which on this
        // application includes serialised Eloquent models of real people
        // (the homepage's why-section, Pulse's dashboard rows). Emptying it
        // is also what `cache:clear` would do, so nothing is lost.
        'cache',
        'cache_locks',
        'sessions',
        'password_reset_tokens',
        'failed_jobs',
        'jobs',
        'job_batches',
        'imports',
        'exports',
        'failed_import_rows',
        'pulse_entries',
        'pulse_aggregates',
        'pulse_values',
        'broadcast_deliveries',
        'seat_holds',
    ];

    /**
     * Left exactly as they are, because nothing in them is about a person.
     *
     * Listed rather than defaulted to, so that adding a table is a decision
     * somebody records here instead of an omission the scrubber forgives.
     *
     * @var list<string>
     */
    public const KEEP = [
        'article_references',
        'articles',
        'booking_lines',
        'booking_status_transitions',
        'booking_travellers',
        // A place on an additional trip: two ids and an amount (Phase 3e).
        'excursion_participants',
        // What a ledger entry was for: a company's own list of words.
        'ledger_categories',
        // A card or tag: a serial, a random token and a print count. The
        // person is on the booking traveller it hangs off, and the token
        // opens nothing on its own — the Scan page needs a staff login
        // and `card.scan` before it resolves one.
        'cards',
        // What a dollar was worth on a day; set by staff, about nobody.
        'exchange_rates',
        // The pages Rihla opened under a support grant: paths, no person.
        'support_visits',
        // The inhabited islands (Phase 3d): reference data, about nobody.
        'islands',
        // An amount and a date; the person is on the booking.
        'payment_schedules',
        'departure_costs',
        'departure_hotels',
        'departures',
        'guide_steps',
        'hero_banners',
        'itinerary_items',
        'knowledge_articles',
        'learning_modules',
        'learning_path_module',
        'learning_paths',
        'location_misconceptions',
        'media',
        'migrations',
        'model_has_permissions',
        'model_has_roles',
        'module_completions',
        'packages',
        'payment_transactions',
        'permissions',
        'price_tiers',
        // Product content, not people. A property's name, description and
        // house rules are what the public page already shows, and its room
        // types are what a night in it buys. The partner *behind* it is
        // scrubbed above; the building is not a person.
        'properties',
        'room_types',
        // A season and a blocked night are facts about a building's
        // calendar. Nobody is named in either.
        'rates',
        'blocked_dates',
        // A listing's photographs and its physical rooms — §16.5. Pictures
        // of a building and "Room 4, first floor"; nobody is named.
        'property_photos',
        'property_units',
        // A listing's add-ons and their prices — §16 Phase 15. Product
        // content; what a guest picked lives on their stay's bill.
        'property_addons',
        // A listing's promotions and long-stay discounts — §16 Phase 16.
        'stay_discounts',
        // Who works for which host, and in which role — §16.13. The people
        // are `users`, scrubbed above; the join names nobody.
        'host_memberships',
        // Who works for which Umrah company, and in which role (companies
        // plan, Phase 2a). The people are `users`, scrubbed above.
        'company_memberships',
        // A host's month in figures — §16.9. A business's takings and
        // Rihla's commission; no guest is named in a row.
        'host_statements',
        // Transfers Rihla made to a business — §16 Phase 16. An amount, a
        // date and a bank reference; the account is on `partners`, above.
        'payouts',
        // Rihla's invoices to an Umrah company (billing automation). One
        // business billing another: an amount, a month and a bank
        // reference; nobody is named in a row.
        'company_invoices',
        // Boats, routes and the timetable (docs/TRANSPORT_PLAN.md): an
        // operator's equipment and schedule; nobody is named.
        'vessels',
        'boat_routes',
        'sailings',
        // A boat operator's people and statements (T5): who works where and
        // money between businesses, as host_memberships and host_statements.
        'operator_memberships',
        'operator_statements',
        // What Rihla transferred against those statements (follow-ups,
        // item 4): an amount, a date and a bank reference, as `payouts`.
        'operator_payouts',
        // The visa list (A3): countries, types, fees — nobody's data.
        'visa_products',
        'quiz_options',
        'quiz_questions',
        'role_has_permissions',
        'roles',
        'roll_calls',
        'rooms',
        'trips',
        'why_features',
        'why_sections',
        'ziyarah_locations',
    ];

    /**
     * Every table this class has an opinion about.
     *
     * @return list<string>
     */
    public static function classified(): array
    {
        return array_values(array_unique(array_merge(
            array_keys(self::SCRUB),
            self::EMPTY_OUT,
            self::KEEP,
        )));
    }

    /**
     * Tables in the database that nobody has classified.
     *
     * The reason the command exists in this shape. A non-empty result means
     * somebody added a table and did not say whether it holds personal
     * data, and the safe reading of silence is that it does.
     *
     * @param  list<string>  $inDatabase
     * @return list<string>
     */
    public static function unclassified(array $inDatabase): array
    {
        return array_values(array_diff($inDatabase, self::classified()));
    }

    /**
     * Tables this class names that the database does not have.
     *
     * Harmless to scrub, but worth reporting: it usually means a table was
     * renamed and one half of the rename was missed.
     *
     * @param  list<string>  $inDatabase
     * @return list<string>
     */
    public static function stale(array $inDatabase): array
    {
        return array_values(array_diff(self::classified(), $inDatabase));
    }
}
