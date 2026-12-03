<?php

use App\Filament\Pages\SocialSettings;
use App\Filament\Resources\Media\MediaResource;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\BooksController;
use App\Http\Controllers\DevicesController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PaymentSlipController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SecondFactorController;
use App\Http\Controllers\SitemapController;
use App\Models\Media;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Companies\Http\Controllers\CompanyAppController;
use Modules\Companies\Http\Controllers\CompanyInvoiceController;
use Modules\Content\Filament\Resources\GuideSteps\GuideStepResource;
use Modules\Content\Filament\Resources\HeroBanners\HeroBannerResource;
use Modules\Content\Filament\Resources\WhySections\WhySectionResource;
use Modules\Content\Http\Controllers\Admin\TripController as AdminTripController;
use Modules\Content\Http\Controllers\ArticleController;
use Modules\Content\Http\Controllers\KnowledgeController;
use Modules\Content\Http\Controllers\LearningController;
use Modules\Content\Http\Controllers\PeopleController;
use Modules\Content\Http\Controllers\TripController;
use Modules\Content\Http\Controllers\ZiyarahController;
use Modules\Content\Models\GuideStep;
use Modules\Content\Models\Trip;
use Modules\Stays\Http\Controllers\HostJoinController;
use Modules\Stays\Http\Controllers\HostPageController;
use Modules\Stays\Http\Controllers\HostSubdomainController;
use Modules\Stays\Http\Controllers\MyStayController;
use Modules\Stays\Http\Controllers\StayCheckoutController;
use Modules\Stays\Http\Controllers\StayReviewController;
use Modules\Stays\Http\Controllers\StaysController;
use Modules\Transport\Http\Controllers\BoatController;
use Modules\Transport\Http\Controllers\BoatScanRedirect;
use Modules\Transport\Http\Controllers\TransportRequestController;
use Modules\Travel\Http\Controllers\TravelController;
use Modules\Umrah\Http\Controllers\BookingController;
use Modules\Umrah\Http\Controllers\DocumentController;
use Modules\Umrah\Http\Controllers\EnquiryController;
use Modules\Umrah\Http\Controllers\FamilyController;
use Modules\Umrah\Http\Controllers\InvoiceController;
use Modules\Umrah\Http\Controllers\LeaderController;
use Modules\Umrah\Http\Controllers\OperationsController;
use Modules\Umrah\Http\Controllers\PackageComparisonController;
use Modules\Umrah\Http\Controllers\PackageController;
use Modules\Umrah\Http\Controllers\PortalAccountController;
use Modules\Umrah\Http\Controllers\PortalAgreementController;
use Modules\Umrah\Http\Controllers\PortalController;
use Modules\Umrah\Http\Controllers\StaffInvoiceController;
use Modules\Umrah\Http\Controllers\WaitlistController;

// Host subdomains — §16 Phase 16. `{slug}.rihla.mv` opens the host's page.
// Registered first, and only when a domain is configured: a route with no
// domain matches every host name, so these must be found before the
// catch-alls below or `coral.rihla.mv/` would serve the homepage.
if (filled($hostSubdomainDomain = config('marketplace.host_subdomains.domain'))) {
    Route::domain('{hostSlug}.'.$hostSubdomainDomain)
        ->where(['hostSlug' => HostSubdomainController::pattern()])
        ->group(function (): void {
            Route::get('/{any?}', HostSubdomainController::class)->where('any', '.*')->name('host.subdomain');
        });
}

// Public routes
//
// Every public URL carries its locale as the first path segment (/en/trips,
// /dv/trips). Previously both languages shared one path and the choice lived
// in the session, so each page had exactly one indexable URL — search engines
// could only ever see English — and a link shared with someone showed them
// whichever language *they* had last selected, not the one the sender saw.
//
// Views did not have to change: SetLocale calls URL::defaults(['locale' => …]),
// so route('trips.show', $slug) keeps working and emits the right prefix.
Route::prefix('{locale}')->where(['locale' => 'en|dv|ar'])->group(function () {
    Route::get('/', [HomeController::class, 'index'])->name('home');
    // Additive. /trips is untouched and still served by TripController; a
    // package is the product and a departure one dated run of it, which is
    // what makes seats, a countdown, an itinerary and hotel distances
    // possible. Nothing redirects between the two yet — retiring `trips` is
    // a decision for after a full season runs on the new model.
    Route::get('/packages', [PackageController::class, 'index'])->name('packages.index');
    // Before the {slug} route, or "compare" is read as a package slug.
    Route::get('/packages/compare', PackageComparisonController::class)->name('packages.compare');
    Route::get('/packages/{slug}', [PackageController::class, 'show'])->name('packages.show');

    // Checkout. Step one hangs off the package because that is where the
    // visitor is standing; the rest do not carry an identifier at all — the
    // booking is held in the session, because a reference in the path would
    // let anyone who guessed one read a stranger's passport details.
    Route::get('/packages/{slug}/book', [BookingController::class, 'start'])->name('booking.start');
    Route::post('/packages/{slug}/book', [BookingController::class, 'hold'])
        ->middleware('throttle:public-form')->name('booking.hold');
    Route::get('/book/travellers', [BookingController::class, 'travellers'])->name('booking.travellers');
    Route::post('/book/travellers', [BookingController::class, 'storeTravellers'])->name('booking.travellers.store');
    Route::get('/book/review', [BookingController::class, 'review'])->name('booking.review');
    Route::post('/book/review', [BookingController::class, 'confirm'])->name('booking.confirm');
    Route::get('/book/confirmation', [BookingController::class, 'confirmation'])->name('booking.confirmation');

    // The waiting list for a full departure. The claim link hands over seats
    // that are already held, so it is signed and expires with the offer —
    // a guessable URL would let anybody take somebody else's.
    Route::post('/packages/{slug}/waitlist', [WaitlistController::class, 'join'])
        ->middleware('throttle:public-form')->name('waitlist.join');
    Route::get('/waitlist/claim/{entry}', [WaitlistController::class, 'claim'])
        ->name('waitlist.claim')
        ->middleware('signed');

    // The Pilgrim Portal (§6.1).
    //
    // Two routes are outside the gate on purpose: the door, which spends a
    // link and is the only place a token ever appears, and the locked page
    // it lands on when the link will not work. Everything else is behind
    // `portal`, which reads the booking from the session — no portal URL
    // carries an identifier, so editing the address bar shows a visitor
    // their own booking or nothing.
    Route::get('/portal/enter/{token}', [PortalController::class, 'enter'])->name('portal.enter');
    Route::get('/portal/locked', [PortalController::class, 'locked'])->name('portal.locked');
    // Signing in with a mobile number and a password (companies plan, Phase
    // 3h): outside the gate, because it is the other door.
    Route::get('/portal/login', [PortalAccountController::class, 'showLogin'])->name('portal.login');
    Route::post('/portal/login', [PortalAccountController::class, 'login'])
        ->middleware('throttle:portal-login')->name('portal.login.attempt');

    Route::middleware('portal')->group(function () {
        Route::get('/portal', [PortalController::class, 'home'])->name('portal.home');
        Route::get('/portal/documents', [PortalController::class, 'documents'])->name('portal.documents');
        Route::post('/portal/documents', [PortalController::class, 'storeDocument'])
            ->middleware('throttle:portal-write')->name('portal.documents.store');
        Route::post('/portal/payments', [PortalController::class, 'storePayment'])
            ->middleware('throttle:portal-write')->name('portal.payments.store');
        Route::post('/portal/leave', [PortalController::class, 'leave'])->name('portal.leave');
        Route::get('/portal/bookings', [PortalAccountController::class, 'bookings'])->name('portal.bookings');
        Route::post('/portal/bookings', [PortalAccountController::class, 'choose'])->name('portal.bookings.choose');
        Route::post('/portal/password', [PortalAccountController::class, 'choosePassword'])
            ->middleware('throttle:portal-login')->name('portal.password');

        // §6.2 puts the family-sharing controls in the pilgrim's hands, so
        // they live behind the pilgrim's own gate and there is no staff
        // path to any of them.
        Route::get('/portal/family', [PortalController::class, 'family'])->name('portal.family');
        Route::post('/portal/family', [PortalController::class, 'storeFamilyLink'])
            ->middleware('throttle:portal-write')->name('portal.family.store');
        Route::patch('/portal/family/{familyAccess}', [PortalController::class, 'updateFamilyLink'])->name('portal.family.update');
        Route::delete('/portal/family/{familyAccess}', [PortalController::class, 'revokeFamilyLink'])->name('portal.family.revoke');

        // The booking's own paperwork. The invoice takes no identifier at
        // all; the receipt names a payment and the controller proves it
        // belongs to this booking before rendering a byte.
        // The Learning Academy (§7.3). Behind the portal session, because
        // the plan is personal: it names what this pilgrim has and has not
        // read, and is keyed to their departure date.
        Route::get('/portal/learn', [LearningController::class, 'index'])->name('learning.index');
        Route::get('/portal/learn/{slug}', [LearningController::class, 'show'])->name('learning.show');
        Route::post('/portal/learn/{slug}', [LearningController::class, 'submitQuiz'])
            ->middleware('throttle:learning')->name('learning.quiz');

        // Ask a Scholar (§6.4). Declared before /learn/{slug} would catch
        // it — "questions" is not a module slug, and the ordering trap is
        // the same one the packages and ziyarah routes carry a note about.
        Route::get('/portal/questions', [LearningController::class, 'questions'])->name('learning.questions');
        Route::post('/portal/questions', [LearningController::class, 'askQuestion'])
            ->middleware('throttle:learning')->name('learning.questions.store');
        // §9.6's assistant, in front of the scholar's queue rather than
        // beside it. It answers only from approved content or hands over.
        Route::post('/portal/questions/guide', [LearningController::class, 'askTheGuide'])
            ->middleware('throttle:assistant')->name('learning.questions.guide');

        Route::get('/portal/invoice', [InvoiceController::class, 'invoice'])->name('portal.invoice');
        // The booking agreement (Phase 3h, part 3), once the company has terms.
        Route::get('/portal/agreement', [PortalAgreementController::class, 'show'])->name('portal.agreement');
        Route::post('/portal/agreement', [PortalAgreementController::class, 'sign'])
            ->middleware('throttle:portal-write')->name('portal.agreement.sign');
        Route::post('/portal/agreement/paper', [PortalAgreementController::class, 'upload'])
            ->middleware('throttle:portal-write')->name('portal.agreement.paper');
        Route::get('/portal/agreement/pdf', [PortalAgreementController::class, 'pdf'])->name('portal.agreement.pdf');
        // Their travel letters, without passport numbers (Phase 3h).
        Route::get('/portal/letters', [PortalAccountController::class, 'letters'])->name('portal.letters');
        Route::get('/portal/receipt/{payment}', [InvoiceController::class, 'receipt'])->name('portal.receipt');
    });

    // The Tour Leader Portal (§6.3).
    //
    // A company's leaders reach it from their company's panel, with
    // `?company=` (companies plan, Phase 4e): it stays behind the panel's own
    // sign-in and second step on this address rather than asking a leader
    // to sign in again on the company's site.
    //
    // Behind `auth` and a permission, not a portal token: a leader is a
    // member of staff with a login, and these pages carry pilgrim names,
    // ages and who is sharing a room with whom. The controller narrows
    // further to the departures this person's profile is assigned to, so an
    // account with no profile sees nothing rather than everything.
    Route::middleware(['auth', 'mfa', 'company.request', 'can:attendance.create'])->prefix('leader')->name('leader.')->group(function () {
        Route::get('/', [LeaderController::class, 'index'])->name('index');
        Route::get('/{departure}', [LeaderController::class, 'departure'])->name('departure');
        Route::get('/{departure}/snapshot', [LeaderController::class, 'snapshot'])->name('snapshot');
        Route::get('/{departure}/count/{rollCall}', [LeaderController::class, 'count'])->name('count');

        // Everything the phone queued while it had no signal. A POST, and
        // therefore never served from the service worker's cache — a
        // replayed write out of a cache would be a mark nobody made.
        Route::post('/sync', [LeaderController::class, 'sync'])->name('sync');
    });

    // The Family Portal (§6.2).
    //
    // The same shape as the Pilgrim Portal and deliberately not the same
    // gate: `family`, not `portal`. A family session must never satisfy a
    // pilgrim-portal check — the two carry different amounts of somebody's
    // life, and sharing the middleware is how they end up sharing a bug.
    Route::get('/family/enter/{token}', [FamilyController::class, 'enter'])->name('family.enter');
    Route::get('/family/locked', [FamilyController::class, 'locked'])->name('family.locked');

    Route::middleware('family')->group(function () {
        Route::get('/family', [FamilyController::class, 'home'])->name('family.home');
        Route::post('/family/leave', [FamilyController::class, 'leave'])->name('family.leave');
    });

    Route::get('/people', [PeopleController::class, 'index'])->name('people.index');

    Route::get('/articles', [ArticleController::class, 'index'])->name('articles.index');
    Route::get('/articles/{slug}', [ArticleController::class, 'show'])->name('articles.show');

    Route::get('/trips', [TripController::class, 'index'])->name('trips.index');
    Route::get('/trips/{slug}', [TripController::class, 'show'])->name('trips.show');
    Route::get('/gallery', [MediaController::class, 'gallery'])->name('gallery');
    Route::get('/social', [PageController::class, 'social'])->name('social');
    Route::get('/contact', [PageController::class, 'contact'])->name('contact');
    // §8.1: a message sent here becomes a tracked lead with somewhere to
    // put an owner and a next action, rather than another line in a shared
    // inbox.
    Route::post('/contact', [EnquiryController::class, 'store'])
        ->middleware('throttle:public-form')->name('enquiries.store');
    Route::get('/guide', [PageController::class, 'guide'])->name('guide');
    Route::get('/guide/pdf', [PageController::class, 'guidePdf'])->name('guide.pdf');

    // The Stays line — §15.3 (Phase 8.2), §15.4 (Phase 9.4). Each strand
    // is gated by the service registry: off is a 404, coming_soon shows the
    // page and takes an enquiry, on adds the listing and booking.
    //
    // The hub is not gated by the middleware, because no single service
    // owns it — the controller 404s when every strand is off.
    Route::get('/stays', [StaysController::class, 'index'])->name('stays.index');
    Route::get('/stays/guesthouses', [StaysController::class, 'guesthouses'])
        ->middleware('service:stays_guesthouses')->name('stays.guesthouses');
    Route::get('/stays/island-holidays', [StaysController::class, 'islandHolidays'])
        ->middleware('service:stays_island_holidays')->name('stays.island-holidays');
    Route::get('/stays/rooms', [StaysController::class, 'rooms'])
        ->middleware('service:stays_rooms')->name('stays.rooms');

    // **Declared last on purpose.** Laravel matches in order, so this must
    // come after the three strand routes or a property slugged
    // "guesthouses" would answer for them. Property::RESERVED_SLUGS is the
    // other half of that guard — it stops such a slug being minted at all,
    // because a shared link that silently goes somewhere else is worse than
    // one that 404s.
    //
    // The share kit — §15.4 (Phase 9.5). Both declared *before* the
    // catch-all below, for the same ordering reason: `{property}` would
    // otherwise swallow `card.png` as a slug.
    // A review invitation — §16.11. Before `{property}`: "review" is a
    // reserved listing slug.
    Route::get('/stays/review/{token}', [StayReviewController::class, 'show'])->name('stays.review');
    Route::post('/stays/review/{token}', [StayReviewController::class, 'store'])
        ->middleware('throttle:stay-book')->name('stays.review.store');

    // Browse by atoll — §16 Phase 15. "atolls" is a reserved listing slug.
    Route::get('/stays/atolls', [StaysController::class, 'atolls'])->name('stays.atolls');

    // A host's own page — §16.8. Before `{property}` for the same reason:
    // "hosts" is a reserved listing slug, and these must be matched first.
    Route::get('/stays/hosts', [HostPageController::class, 'index'])->name('stays.hosts');
    Route::get('/stays/hosts/{partner:slug}/card.png', [HostPageController::class, 'shareCard'])->name('stays.host.card');
    Route::get('/stays/hosts/{partner:slug}', [HostPageController::class, 'show'])->name('stays.host');

    Route::get('/stays/{property}/card.png', [StaysController::class, 'shareCard'])->name('stays.card');
    Route::get('/stays/{property}/sheet.pdf', [StaysController::class, 'factSheet'])->name('stays.sheet');

    // Booking a stay — §16.7 (Phase 13.3). Two segments, so neither can
    // be shadowed by `{property}` below; the POST is throttled per IP and
    // honeypotted like the enquiry form.
    Route::get('/stays/{property}/book', [StayCheckoutController::class, 'start'])->name('stays.book');
    Route::post('/stays/{property}/book', [StayCheckoutController::class, 'store'])
        ->middleware('throttle:stay-book')->name('stays.book.store');

    Route::get('/stays/{property}', [StaysController::class, 'show'])->name('stays.show');

    // Boats between islands — docs/TRANSPORT_PLAN.md (T2). Off is a 404;
    // coming soon shows the timetable without selling a seat.
    Route::middleware('service:transport')->group(function () {
        Route::get('/boats', [BoatController::class, 'index'])->name('transport.index');
        Route::get('/boats/sailings/{sailing}/book', [BoatController::class, 'book'])->name('transport.book');
        Route::post('/boats/sailings/{sailing}/book', [BoatController::class, 'store'])
            ->middleware('throttle:stay-book')->name('transport.book.store');
        // Found by a random key, never the counted reference — see
        // BookingFlowTest::test_no_checkout_url_carries_a_booking_identifier.
        Route::get('/boats/tickets/{key}', [BoatController::class, 'tickets'])
            ->where('key', '[A-Za-z0-9]{40}')->name('transport.tickets');
        // Follow-ups, item 7: the tickets as a PDF, while the booking holds seats.
        Route::get('/boats/tickets/{key}/pdf', [BoatController::class, 'pdf'])
            ->where('key', '[A-Za-z0-9]{40}')->name('transport.tickets.pdf');
        // Follow-ups, item 1: the customer's transfer slip, as a claim for Finance.
        Route::post('/boats/tickets/{key}/slip', [BoatController::class, 'slip'])
            ->where('key', '[A-Za-z0-9]{40}')->middleware('throttle:public-form')->name('transport.tickets.slip');

        // Cargo and charters (T4): asked for, quoted, paid, delivered.
        Route::get('/boats/request', [TransportRequestController::class, 'create'])->name('transport.requests.create');
        Route::post('/boats/request', [TransportRequestController::class, 'store'])
            ->middleware('throttle:public-form')->name('transport.requests.store');
        Route::get('/boats/requests/{key}', [TransportRequestController::class, 'show'])
            ->where('key', '[A-Za-z0-9]{40}')->name('transport.requests.show');
        Route::post('/boats/requests/{key}/slip', [TransportRequestController::class, 'slip'])
            ->where('key', '[A-Za-z0-9]{40}')->middleware('throttle:public-form')->name('transport.requests.slip');
    });

    // Travel agency — docs/TRAVEL_AGENCY_PLAN.md (A1). Off is a 404; coming
    // soon and on both take a "plan my trip" request.
    Route::middleware('service:travel')->group(function () {
        Route::get('/travel', [TravelController::class, 'index'])->name('travel.index');
        Route::post('/travel', [TravelController::class, 'store'])
            ->middleware('throttle:public-form')->name('travel.store');
        Route::get('/travel/requests/{key}', [TravelController::class, 'show'])
            ->where('key', '[A-Za-z0-9]{40}')->name('travel.requests.show');
        Route::post('/travel/requests/{key}/slip', [TravelController::class, 'slip'])
            ->where('key', '[A-Za-z0-9]{40}')->middleware('throttle:public-form')->name('travel.requests.slip');
        Route::post('/travel/requests/{key}/accept', [TravelController::class, 'accept'])
            ->where('key', '[A-Za-z0-9]{40}')->middleware('throttle:public-form')->name('travel.requests.accept');
        // A2: the issued ticket, voucher or visa, for whoever holds the key.
        Route::get('/travel/requests/{key}/documents/{document}', [TravelController::class, 'document'])
            ->where(['key' => '[A-Za-z0-9]{40}', 'document' => '[0-9]+'])->name('travel.requests.document');
        // A3: one document on a visa checklist, sent by the customer.
        Route::post('/travel/requests/{key}/visas/{application}/items/{item}', [TravelController::class, 'visaDocument'])
            ->where(['key' => '[A-Za-z0-9]{40}', 'application' => '[0-9]+', 'item' => '[0-9]+'])
            ->middleware('throttle:public-form')->name('travel.requests.visa-document');
    });

    // The guest's own stay — §16.7. Entered by a link that is spent for a
    // session, exactly as the Pilgrim Portal is, and behind its own gate:
    // a portal session never opens a stay, nor a stay session the portal.
    Route::get('/my-stay/enter/{token}', [MyStayController::class, 'enter'])->name('my-stay.enter');
    Route::get('/my-stay/locked', [MyStayController::class, 'locked'])->name('my-stay.locked');

    Route::middleware('my-stay')->group(function () {
        Route::get('/my-stay', [MyStayController::class, 'home'])->name('my-stay.home');
        Route::post('/my-stay/payments', [MyStayController::class, 'storePayment'])
            ->middleware('throttle:portal-write')->name('my-stay.payments.store');
        Route::post('/my-stay/cancel', [MyStayController::class, 'cancel'])->name('my-stay.cancel');
        Route::get('/my-stay/confirmation.pdf', [MyStayController::class, 'confirmation'])->name('my-stay.confirmation');
        Route::post('/my-stay/leave', [MyStayController::class, 'leave'])->name('my-stay.leave');
        Route::post('/my-stay/messages', [MyStayController::class, 'storeMessage'])
            ->middleware('throttle:stay-message')->name('my-stay.messages');
        Route::post('/my-stay/review', [StayReviewController::class, 'storeFromStay'])
            ->middleware('throttle:stay-book')->name('my-stay.review');
    });

    // The Ziyarah Guide (§7.2). The manifest is declared before {slug} or
    // "offline" is read as a location slug — the same ordering trap the
    // package comparison route carries a comment about.
    // The Knowledge Centre a pilgrim can actually read (§7.1). Built with
    // §9.6's assistant, which must cite it — and a citation nobody can open
    // and check is not a citation.
    Route::get('/knowledge', [KnowledgeController::class, 'index'])->name('knowledge.index');
    Route::get('/knowledge/{slug}', [KnowledgeController::class, 'show'])->name('knowledge.show');

    Route::get('/ziyarah', [ZiyarahController::class, 'index'])->name('ziyarah.index');
    Route::get('/ziyarah/offline', [ZiyarahController::class, 'offlineManifest'])->name('ziyarah.manifest');
    Route::get('/ziyarah/{slug}', [ZiyarahController::class, 'show'])->name('ziyarah.show');
});

// The bare domain picks a language from the session, then Accept-Language, and
// forwards. Deliberately a 302: the target varies per visitor, so a permanent
// redirect would be cached by the browser and pin them to one language.
Route::get('/', [PageController::class, 'root'])->name('root');

// The pre-prefix URLs. Existing links, bookmarks and anything already indexed
// keep working and are moved onto the canonical localised URL.
foreach ([
    'trips' => 'trips.index',
    'gallery' => 'gallery',
    'social' => 'social',
    'contact' => 'contact',
    'guide' => 'guide',
    'guide/pdf' => 'guide.pdf',
] as $legacyPath => $routeName) {
    Route::get($legacyPath, fn () => redirect()->route($routeName, [], 301));
}

Route::get('trips/{slug}', fn (string $slug) => redirect()->route('trips.show', $slug, 301));

// One sitemap covering both languages, each entry carrying xhtml:link
// alternates so the two locales are read as one page in two languages rather
// than as duplicate content competing with each other.
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
// Only ever reached on a company's address, where .htaccess sends it here
// (companies plan, Phase 4b); everywhere else the file in public/ answers.
Route::get('/robots.txt', [SitemapController::class, 'robots'])->name('robots');

// Each company's installable app (companies plan, Phase 4d). Answered only
// on a company's address; rihla.mv keeps its files in public/.
Route::get('/manifest.webmanifest', [CompanyAppController::class, 'manifest'])->name('site.manifest');
Route::get('/site-icon-{size}.png', [CompanyAppController::class, 'icon'])->whereNumber('size')->name('site.icon');
Route::get('/site-sw.js', [CompanyAppController::class, 'worker'])->name('site.worker');
Route::get('/offline', [CompanyAppController::class, 'offline'])->name('site.offline');

// Accepting an invitation to a host's team — §16.10. Outside `/host`, so
// Filament's `/host/{tenant}/…` routes can never answer for it.
Route::get('/join/host/{token}', [HostJoinController::class, 'show'])->name('host.join');
Route::post('/join/host/{token}', [HostJoinController::class, 'accept'])
    ->middleware(['auth', 'throttle:stay-book'])->name('host.join.accept');
Route::post('/join/host/{token}/account', [HostJoinController::class, 'register'])
    ->middleware(['guest', 'throttle:stay-book'])->name('host.join.register');

// Not localised in the path: the caller states the language it wants with
// ?locale=, and the response is JSON rather than a page to be indexed.
Route::get('/api/guide-steps', [PageController::class, 'guideStepsApi'])->name('guide.api');

// Locale switching. The parameter is `code`, not `locale`, so that the default
// registered by URL::defaults() does not get substituted into it — that would
// make every switch link point at the language the visitor is already reading.
Route::get('/lang/{code}', [PageController::class, 'setLocale'])->name('locale.switch');

// A boat ticket's QR (docs/TRANSPORT_PLAN.md, T3/T5): signed-in crew are sent
// to the boarding page of the panel they work in. Not locale-prefixed.
Route::get('/boat-scan', BoatScanRedirect::class)->middleware('auth')->name('transport.scan');

// Authenticated routes
//
// `dashboard` is the name Breeze's auth controllers redirect to after
// registration, email verification and password confirmation. The name existed
// only as `admin.dashboard` (it sits inside the `admin.` group below), so every
// one of those flows threw RouteNotFoundException and returned a 500. Admins
// are forwarded to the admin panel; everyone else gets the plain dashboard,
// which is why this is not simply an alias for the admin route.
Route::middleware(['auth', 'mfa', 'company.request'])->group(function () {
    Route::get('/dashboard', function () {
        return Gate::allows('admin')
            ? redirect()->route('admin.dashboard')
            : view('dashboard');
    })->name('dashboard');

    // ProfileController and resources/views/profile/ shipped with the app but
    // were never routed, so the controller was unreachable and `profile.edit`
    // — referenced by the profile forms themselves — did not resolve.
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // The only route to a document file. Signed as well as authenticated:
    // the disk is private and not servable, so this is the single door, and
    // it records who walked through it. Not locale-prefixed — it returns a
    // file, not a page.
    Route::get('/documents/{version}/download', [DocumentController::class, 'download'])
        ->name('documents.download')
        ->middleware('signed');

    // The only route to a transfer slip, on the same terms as a document:
    // signed as well as authenticated, on a private disk, audited on the
    // way through. A slip carries an account number and a name.
    Route::get('/payments/{payment}/slip', [PaymentSlipController::class, 'show'])
        ->name('payments.slip')
        ->middleware('signed');

    // The same two documents, for staff. Authenticated and authorised by the
    // booking policy rather than by a portal session, and deliberately not
    // signed: a member of staff opening a booking they may already read is
    // not the same threat as a link sent over WhatsApp.
    Route::get('/staff-documents/booking/{booking}/invoice', [StaffInvoiceController::class, 'invoice'])
        ->name('staff.invoice');
    Route::get('/staff-documents/payment/{payment}/receipt', [StaffInvoiceController::class, 'receipt'])
        ->name('staff.receipt');
    Route::get('/staff-documents/excursion/{excursionBooking}/invoice', [StaffInvoiceController::class, 'excursion'])
        ->name('staff.excursion-invoice');
    Route::get('/staff-documents/booking/{booking}/agreement', [StaffInvoiceController::class, 'agreement'])
        ->name('staff.agreement');

    // The lists a departure runs on, the cards and the tags — Hijaz's
    // ground operations. Authenticated and authorised by permission, not
    // signed, for the reason the staff documents above give; the
    // controller audits every print. `/staff-lists`, not `/staff/...`:
    // the panel owns that prefix.
    Route::prefix('staff-lists')->name('lists.')->controller(OperationsController::class)->group(function () {
        Route::get('/departure/{departure}/manifest', 'manifest')->name('manifest');
        Route::get('/departure/{departure}/payments', 'payments')->name('payments');
        Route::get('/departure/{departure}/documents', 'documents')->name('documents');
        Route::get('/bus/{busGroup}', 'busList')->name('bus');
        // Travel letters (companies plan, Phase 3h).
        Route::get('/booking/{booking}/letters', 'bookingLetters')->name('letters');
        Route::get('/flight-group/{flightGroup}/letters', 'groupLetters')->name('group-letters');
        Route::get('/hotel/{departureHotel}/rooms', 'roomList')->name('rooms');
        Route::get('/cards/{kind}', 'cards')->name('cards')->whereIn('kind', ['customer', 'luggage']);
    });

    // The company books as CSV (batch C from Hijaz): the same door as the
    // lists, for the same reasons, gated by `books.view` in the controller.
    Route::get('/staff-books/{report}', [BooksController::class, 'csv'])
        ->name('books.csv')
        ->whereIn('report', ['cash', 'months', 'owed', 'collections']);

    // Rihla's invoice to an Umrah company (billing automation): its Owners
    // and Rihla's staff only, checked in the controller.
    Route::get('/company-invoices/{invoice}/pdf', [CompanyInvoiceController::class, 'pdf'])
        ->name('company-invoices.pdf');
});

// Admin routes (require authentication and admin privileges)
Route::middleware(['auth', 'mfa', 'can:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', function () {
        $tripCount = Trip::count();
        $mediaCount = Media::count();
        $guideStepCount = GuideStep::count();

        return view('admin.dashboard', compact('tripCount', 'mediaCount', 'guideStepCount'));
    })->name('dashboard');

    Route::resource('trips', AdminTripController::class);
    // The gallery moved to the staff panel — §9.2. Forwarded for the
    // reason the hero banner redirect below gives.
    Route::get('media/{any?}', fn () => redirect()->to(MediaResource::getUrl('index')))
        ->where('any', '.*')
        ->name('media.moved');

    // The Umrah guide's steps moved to the staff panel — §9.2. Forwarded
    // for the reason the hero banner redirect below gives. The old reorder,
    // toggle and bulk-status endpoints are the table's own controls now.
    Route::get('guide-steps/{any?}', fn () => redirect()->to(GuideStepResource::getUrl('index')))
        ->where('any', '.*')
        ->name('guide-steps.moved');
    // Hero banners moved to the staff panel — §9.2, the first of the Blade
    // screens to go. A redirect rather than a 404, so a bookmark or a link
    // in somebody's notes still lands on the screen that replaced it. GET
    // only: nothing submits to the old endpoints now that their forms are
    // gone, and silently accepting a stale POST would be worse than a 405.
    Route::get('hero-banners/{any?}', fn () => redirect()->to(HeroBannerResource::getUrl('index')))
        ->where('any', '.*')
        ->name('hero-banners.moved');

    Route::get('audit', [AuditLogController::class, 'index'])->name('audit.index');

    // Social links and the contact number moved to the staff panel — §9.2.
    // Forwarded for the reason the hero banner redirect gives.
    Route::get('settings', fn () => redirect()->to(SocialSettings::getUrl()))->name('settings.moved');

    // The "why Rihla" section moved to the staff panel — §9.2. Forwarded
    // rather than removed, so a bookmark still arrives. Two prefixes, because
    // the feature routes were `shallow()`: a card's edit page lived at
    // /admin/features/{id}/edit, not under why-sections. GET only, for the
    // reason the hero banner redirect gives.
    Route::get('why-sections/{any?}', fn () => redirect()->to(WhySectionResource::getUrl('index')))
        ->where('any', '.*')
        ->name('why-sections.moved');
    Route::get('features/{any?}', fn () => redirect()->to(WhySectionResource::getUrl('index')))
        ->where('any', '.*')
        ->name('why-features.moved');
});

/*
|--------------------------------------------------------------------------
| The second step at sign-in — §10.4
|--------------------------------------------------------------------------
|
| Outside the Filament panel on purpose. The challenge has to be reachable
| by somebody who has not yet passed it, and a screen inside the panel that
| the panel's own middleware guards cannot be the way through that
| middleware.
|
| Not locale-prefixed: these are staff screens, and the panel is English.
|
*/
Route::middleware(['auth', 'mfa'])->group(function () {
    Route::get('/two-factor', [SecondFactorController::class, 'settings'])->name('mfa.settings');
    Route::get('/two-factor/set-up', [SecondFactorController::class, 'enrol'])->name('mfa.enrol');
    Route::post('/two-factor/set-up', [SecondFactorController::class, 'confirm'])->name('mfa.confirm');
    Route::get('/two-factor/challenge', [SecondFactorController::class, 'challenge'])->name('mfa.challenge');
    Route::post('/two-factor/challenge', [SecondFactorController::class, 'verify'])->name('mfa.verify');
    Route::post('/two-factor/off', [SecondFactorController::class, 'disable'])->name('mfa.disable');

    // Where this account is signed in. Beside the second factor because
    // it answers the same question from the other side: one says how hard
    // it is to get in, the other says who already is.
    Route::get('/devices', [DevicesController::class, 'index'])->name('devices.index');
    Route::delete('/devices/others', [DevicesController::class, 'destroyOthers'])->name('devices.destroyOthers');
    Route::delete('/devices/{device}', [DevicesController::class, 'destroy'])->name('devices.destroy');
});

require __DIR__.'/auth.php';
