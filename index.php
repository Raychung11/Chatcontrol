<?php
require_once __DIR__ . '/inc/auth.php';
require_once __DIR__ . '/inc/cookie_notice.php';
require_once __DIR__ . '/inc/public_trust.php';

// Logged-in users skip the landing page. Mobile UAs go straight to
// the inbox (that's the thing they came for on a phone); desktop
// keeps its dashboard-first flow. post_login_landing() encapsulates
// the rule so every auth path stays consistent.
if (current_user()) {
    redirect(post_login_landing());
}

$year = date('Y');

// ---- Prices. Everything comes from the same settings as /pricing.php. ----
$lp        = pricing_get();
$lpCur     = $lp['currency'];
$lpPer     = $lp['period_label'];
$lpStPrice = fmt_price($lp['starter_price'],             $lpCur);
$lpBdPrice = fmt_price($lp['bundle_price'],              $lpCur);
$lpPerSeat = fmt_price($lp['per_seat'],                  $lpCur);
$lpEffSeat = fmt_price($lp['effective_per_seat_growth'], $lpCur);
$lpExtra   = fmt_price($lp['extra_seat_price'],          $lpCur);
$lpSeats   = (int)$lp['bundle_seats'];
$lpList    = $lp['per_seat'] * $lpSeats;
$lpSave    = ($lpList > 0 && $lp['bundle_price'] < $lpList)
    ? (int)round((1 - ($lp['bundle_price'] / $lpList)) * 100) : 0;

$bcFree  = (int)platform_setting('broadcast_free_limit', '1000');
$bcPaid  = (int)platform_setting('broadcast_paid_limit', '10000');
$bcPrice = fmt_price((float)platform_setting('broadcast_paid_price', '480'), $lpCur);

$contact = public_contact();

// ---- Questions. Shown on the page and given to search engines as FAQ data. ----
$faqs = [
    ['Do I need a new WhatsApp number?',
     'No. Keep the number your customers already know. You link it the same way you link WhatsApp Web, and WhatsApp keeps working on your phone.'],
    ['Will the AI say something wrong to my customer?',
     'You decide how far it goes. It can write drafts that your staff check and send, answer only the first message of a new chat, or answer every message until someone takes the chat. It works from the price list and FAQ you upload, and words you choose, like "refund" or "manager", hand the chat straight to a person. AI can still make mistakes, so most teams should start with drafts.'],
    ['What does the AI cost?',
     public_ai_cost_text('long') . ' You can set a limit on how many replies it sends by itself each day.'],
    ['When do I start paying?',
     'Setting up is free. Your plan (from ' . $lpStPrice . ' ' . $lpPer . ') starts once you connect a live WhatsApp number and reply to real customers.'],
    ['Can I stop any time?',
     'Yes. There is no yearly contract. If you cancel, your workspace keeps running until the end of the month you have paid for.'],
    ['How do I pay?',
     $lp['payment_methods']],
];

// ---- The try-it chat. Every shop, price and name below is made up. ----
// The first business is also printed as plain HTML, so the page reads
// the same without JavaScript.
$demo = [
    'shop' => ['label' => 'Shop', 'title' => 'Your boutique', 'staff' => 'Aina',
        'gain' => 'Price, stock and postage questions get a ready answer, so your staff spend their time on orders.',
        'qa' => [
            ['Ada saiz M lagi tak?', 'Ada! Baju kurung saiz M, RM 89. Ada biru dan pink. Nak yang mana?', 'price list'],
            ['Pos ke Sabah berapa?', 'Pos ke Sabah RM 14, dalam 4 hingga 6 hari bekerja. Semenanjung RM 8.', 'postage FAQ'],
            ['Boleh tukar saiz?', 'Boleh, dalam 7 hari. Tag kena ada lagi ya. Nak tukar ke saiz apa?', 'returns FAQ'],
        ],
        'hello' => 'Hi, Aina here! Saya dah simpankan satu untuk awak. Nak pos ke alamat mana?'],
    'food' => ['label' => 'Food', 'title' => 'Your restaurant', 'staff' => 'Kumar',
        'gain' => 'Customers order by WhatsApp or a table QR code, and AI turns the message into an order your kitchen can print.',
        'qa' => [
            ['Nak 2 nasi lemak ayam', 'Boleh! 2 nasi lemak ayam berempah, RM 25.80. Pickup atau delivery?', 'menu'],
            ['Esok buka pukul berapa?', 'Esok buka 8 pagi sampai 9 malam. Last order 8.30 malam.', 'opening hours'],
            ['Got vegetarian or not?', 'Yes! Nasi lemak cendawan RM 10.90 and mee goreng sayur RM 9.50.', 'menu'],
        ],
        'hello' => 'Hi, Kumar here. Order dah masuk dapur. Siap dalam 20 minit!'],
    'salon' => ['label' => 'Salon or clinic', 'title' => 'Your salon', 'staff' => 'Mei Ling',
        'gain' => 'The chat can collect the service, date, name and phone number. Your front desk only has to confirm.',
        'qa' => [
            ['Can book haircut this Saturday?', 'Sure! What time suits you? Share your name and phone number, and our front desk will confirm the slot.', 'booking guide'],
            ['Hair colour how much?', 'From RM 180 for short hair and RM 260 for long hair. Would you like to book?', 'price list'],
            ['Got parking?', 'Yes, free parking behind the shop after 6 PM.', 'FAQ'],
        ],
        'hello' => 'Hi, Mei Ling here. Saturday 11 AM is yours. See you!'],
    'property' => ['label' => 'Property', 'title' => 'Your agency', 'staff' => 'Farid',
        'gain' => 'Send new leads to the right branch and share them fairly between your salespeople.',
        'qa' => [
            ['How much is the 3-room unit?', '3-room units start from RM 2,100 a month. May I have your name and budget so our agent can check what is open?', 'unit list'],
            ['Can view this weekend?', 'Viewings run on Saturday and Sunday, 10 AM to 5 PM. Which day works for you?', 'viewing FAQ'],
            ['Deposit berapa bulan?', '2 bulan deposit dan setengah bulan utiliti. Nak aturkan viewing?', 'rental FAQ'],
        ],
        'hello' => 'Hi, Farid here. Saturday 2 PM is open. Meet you at the lobby?'],
    'tuition' => ['label' => 'Tuition', 'title' => 'Your centre', 'staff' => 'Cikgu Siti',
        'gain' => 'Fees, schedule and location are answered from your own brochure. Staff handle the serious enquiries.',
        'qa' => [
            ['Form 4 Maths fee?', 'Form 4 Maths is RM 120 a month for 4 classes. Would you like a trial class?', 'fee list'],
            ['Ada kelas hujung minggu?', 'Ada, Sabtu 10 pagi dan Ahad 2 petang. Anak tingkatan berapa?', 'class schedule'],
            ['Where is your centre?', 'First floor, two doors from the LRT station.', 'FAQ'],
        ],
        'hello' => 'Hi, Cikgu Siti here. I have saved a trial seat for Saturday 10 AM.'],
];
$demo1 = $demo['shop'];

// SEO: canonical URL, share preview text, and the shared image path.
// APP_BASE_URL is the source of truth when defined; falls back to the
// request host so staging domains and vanity hosts render correctly.
$seoBase = defined('APP_BASE_URL') && APP_BASE_URL !== ''
    ? rtrim((string)APP_BASE_URL, '/')
    : ((!empty($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'inbox.aiserve.my'));
$seoTitle = 'Shared WhatsApp inbox with AI replies for Malaysian businesses · AiServe Inbox';
$seoDesc  = 'Answer more WhatsApp enquiries with the team you have. One number, your whole team, AI replies from your own price list. Free to set up, from ' . $lpStPrice . ' a month.';
$seoOgImg = $seoBase . '/assets/img/og-cover.png';

$jsonLd = [
    '@context' => 'https://schema.org',
    '@graph'   => [
        [
            '@type'               => 'SoftwareApplication',
            'name'                => APP_NAME,
            'applicationCategory' => 'BusinessApplication',
            'operatingSystem'     => 'Web',
            'description'         => $seoDesc,
            'url'                 => $seoBase . '/',
            'offers'              => [
                '@type'         => 'Offer',
                'price'         => (string)$lp['starter_price'],
                'priceCurrency' => 'MYR',
                'description'   => 'Free to set up. Plans from ' . $lpStPrice . ' a month once you go live.',
            ],
        ],
        [
            '@type'      => 'FAQPage',
            'mainEntity' => array_map(fn($f) => [
                '@type'          => 'Question',
                'name'           => $f[0],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]],
            ], $faqs),
        ],
    ],
];
?><!doctype html>
<html lang="en-MY">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($seoTitle) ?></title>
  <meta name="description" content="<?= e($seoDesc) ?>">
  <meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1">
  <link rel="canonical" href="<?= e($seoBase . '/') ?>">

  <!-- Link previews in WhatsApp, Facebook, LinkedIn, X and Telegram. -->
  <meta property="og:type" content="website">
  <meta property="og:site_name" content="<?= e(APP_NAME) ?>">
  <meta property="og:title" content="<?= e($seoTitle) ?>">
  <meta property="og:description" content="<?= e($seoDesc) ?>">
  <meta property="og:url" content="<?= e($seoBase . '/') ?>">
  <meta property="og:image" content="<?= e($seoOgImg) ?>">
  <meta property="og:image:width" content="1200">
  <meta property="og:image:height" content="630">
  <meta property="og:locale" content="en_MY">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="<?= e($seoTitle) ?>">
  <meta name="twitter:description" content="<?= e($seoDesc) ?>">
  <meta name="twitter:image" content="<?= e($seoOgImg) ?>">

  <script type="application/ld+json"><?= json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>

  <!-- Own small stylesheet: this page does not load the app's app.css. -->
  <link rel="preload" href="/assets/fonts/gabarito-latin.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="<?= e(asset_url('/assets/css/landing.css')) ?>">
  <script>document.documentElement.className = 'js';</script>
  <?= pwa_head_tags() ?>
</head>
<body>

<header class="nav">
  <div class="wrap">
    <a class="brand" href="/"><span class="brand-dot" aria-hidden="true"></span>AiServe Inbox</a>
    <nav aria-label="Main">
      <a href="#gain">What you gain</a>
      <a href="#how">How it works</a>
      <a href="#plans">Pricing</a>
      <a href="#questions">Questions</a>
    </nav>
    <a class="signin" href="/login.php">Sign in</a>
    <a class="btn btn-small" href="/register.php">Set up free</a>
  </div>
</header>

<main>
<section class="hero">
  <div class="wrap">
    <div>
      <h1>Give your WhatsApp a whole team</h1>
      <p class="lede">One number, and everyone can reply. AI gets the answers ready from your own price list, so fewer enquiries go cold.</p>
      <p class="actions">
        <a class="btn" href="/register.php">Set up free</a>
        <a class="btn btn-line" href="#try">Try a chat</a>
      </p>
      <p class="fine">Plans from <?= e($lpStPrice) ?> <?= e($lpPer) ?> once you go live. Keep your number. No yearly contract.</p>
    </div>

    <div class="try" id="try">
      <fieldset class="pick js-only">
        <legend>What do you run?</legend>
        <?php foreach ($demo as $key => $d): ?>
        <label><input type="radio" name="biz" value="<?= e($key) ?>" <?= $key === 'shop' ? 'checked' : '' ?>><span><?= e($d['label']) ?></span></label>
        <?php endforeach; ?>
      </fieldset>
      <div class="phone">
        <div class="phone-top"><b id="d-title"><?= e($demo1['title']) ?></b><span id="d-who">Nobody assigned</span></div>
        <div class="chat" id="d-log" role="log" aria-label="Example chat" tabindex="0">
          <p class="in"><small>Customer</small><?= e($demo1['qa'][0][0]) ?></p>
          <p class="out draft"><small>AI draft, from your <?= e($demo1['qa'][0][2]) ?></small><?= e($demo1['qa'][0][1]) ?></p>
        </div>
        <div class="controls js-only">
          <div class="mode" role="group" aria-label="Who sends the reply?">
            <button type="button" id="m-draft" aria-pressed="true">Staff checks first</button>
            <button type="button" id="m-auto" aria-pressed="false">AI sends by itself</button>
          </div>
          <p class="hint" id="d-hint">Tap a question your customer might ask</p>
          <div class="asks" id="d-asks"></div>
          <div class="acts">
            <button type="button" id="d-take"><?= e($demo1['staff']) ?> takes over</button>
            <button type="button" id="d-reset">Start again</button>
          </div>
        </div>
      </div>
      <p class="caption">Example only. The replies are pre-written and the prices are made up.</p>
    </div>
  </div>
</section>

<section class="strip" aria-label="Good to know">
  <ul class="wrap">
    <li>Malaysian team</li>
    <li>Support in BM and English</li>
    <li>Pay in ringgit by local transfer</li>
    <li>Works on any phone or laptop</li>
  </ul>
</section>

<section class="yours" aria-live="polite">
  <div class="wrap">
    <?php foreach ($demo as $key => $d): ?>
    <p data-gain="<?= e($key) ?>"<?= $key === 'shop' ? ' class="on"' : '' ?>><b><?= e($d['label']) ?></b> <?= e($d['gain']) ?></p>
    <?php endforeach; ?>
  </div>
</section>

<section id="gain" class="wrap">
  <div class="gain-head">
    <h2>Same WhatsApp, less chaos</h2>
    <div class="mode js-only" role="group" aria-label="Compare">
      <button type="button" id="g-now" aria-pressed="false">Today</button>
      <button type="button" id="g-with" aria-pressed="true">With AiServe</button>
    </div>
  </div>
  <div class="gains" id="gains">
    <?php
    $gains = [
      ['A 10 PM enquiry waits until morning', 'Late-night questions get answers',
       'Let the AI reply by itself after hours. Your team carries on from there.'],
      ['Every chat lives on one staff\'s phone', 'The chats stay with the company',
       'Everyone works in one inbox. When someone leaves, remove their login and keep the customers.'],
      ['Two staff quote two different prices', 'One customer, one person in charge',
       'Each chat has a name on it, so everyone knows who is replying.'],
      ['"Berapa harga?" twenty times a day', 'Less typing, more selling',
       'Replies are drafted from your price list, menu or FAQ, even for new staff.'],
      ['An angry customer tells you replies are slow', 'You spot slow replies first',
       'See who is still waiting and how fast each person replies.'],
      ['Old enquiries sink and get forgotten', 'Old enquiries get a second chance',
       'Tag customers by what they wanted, then send that group your next offer.'],
    ];
    foreach ($gains as [$before, $title, $body]): ?>
    <article>
      <p class="before"><span class="sr">Today: </span><?= e($before) ?></p>
      <div class="after"><h3><?= e($title) ?></h3><p><?= e($body) ?></p></div>
    </article>
    <?php endforeach; ?>
  </div>
</section>

<section class="calc">
  <div class="wrap">
    <div>
      <h2>What do slow replies cost you?</h2>
      <p>Slide to your own numbers. These are only an example.</p>
      <form id="calc" onsubmit="return false">
        <?php
        $sliders = [
          ['c-missed', 'Late or missed enquiries a week', 0, 50, 1, 5, 9999],
          ['c-buy',    'Out of 10, how many might have bought?', 0, 10, 1, 2, 10],
          ['c-order',  'Your average sale (' . $lpCur . ')', 0, 1000, 10, 80, 999999],
        ];
        foreach ($sliders as [$id, $label, $min, $max, $step, $val, $cap]): ?>
        <div class="slide">
          <label for="<?= $id ?>"><?= e($label) ?></label>
          <input id="<?= $id ?>" type="number" inputmode="numeric" min="<?= $min ?>" max="<?= $cap ?>" value="<?= $val ?>">
          <input class="js-only" type="range" data-for="<?= $id ?>" aria-label="<?= e($label) ?>, slider" min="<?= $min ?>" max="<?= $max ?>" step="<?= $step ?>" value="<?= $val ?>">
        </div>
        <?php endforeach; ?>
      </form>
    </div>
    <div class="result" aria-live="polite">
      <p>Sales at risk each month</p>
      <p class="big"><?= e($lpCur) ?> <span id="c-lost">347</span></p>
      <p id="c-cover">Win back 2 sales a month and the <?= e($lpBdPrice) ?> team plan is covered.</p>
      <p class="fine">An estimate from your numbers, not a promise. AI usage is extra.</p>
    </div>
  </div>
</section>

<section id="how" class="wrap">
  <h2>Set up in three steps</h2>
  <ol class="steps">
    <li><h3>Make your workspace</h3><p>Company name, email, password. Free to set up and look around.</p></li>
    <li><h3>Scan the QR code</h3><p>Use your business phone, the same way you link WhatsApp Web. New messages land in your inbox.</p></li>
    <li><h3>Add your price list and team</h3><p>Upload a PDF, Word file or FAQ, invite your staff, and choose how much the AI does.</p></li>
  </ol>
</section>

<section id="plans" class="plan-zone">
  <div class="wrap">
    <h2>Find your plan</h2>
    <form class="finder js-only" id="finder" onsubmit="return false"
          data-cur="<?= e($lpCur) ?>" data-per="<?= e($lpPer) ?>"
          data-starter="<?= e((string)$lp['starter_price']) ?>" data-starter-seats="<?= (int)$lp['starter_seats'] ?>"
          data-bundle="<?= e((string)$lp['bundle_price']) ?>" data-bundle-seats="<?= $lpSeats ?>"
          data-extra="<?= e((string)$lp['extra_seat_price']) ?>">
      <div class="slide">
        <label for="p-staff">How many people reply?</label>
        <output id="p-count" for="p-staff">5</output>
        <input id="p-staff" type="range" min="1" max="30" value="5">
      </div>
      <label class="tick"><input type="checkbox" id="p-auto"><span>I want automatic replies and reports</span></label>
      <label class="tick"><input type="checkbox" id="p-many"><span>I have more than one WhatsApp number</span></label>
      <p class="answer" id="p-answer" aria-live="polite"></p>
    </form>
    <div class="plans">
      <article data-plan="starter">
        <h3>Starter</h3>
        <p class="price"><b><?= e($lpStPrice) ?></b> <?= e($lpPer) ?></p>
        <ul>
          <li>Up to <?= (int)$lp['starter_seats'] ?> staff</li>
          <li>1 WhatsApp number</li>
          <li>Shared inbox, notes and tags</li>
          <li>AI drafts from your price list and FAQ</li>
          <li>Web chat for your site, with QR code</li>
        </ul>
        <a class="btn btn-quiet" href="/register.php?plan=starter">Set up Starter free</a>
      </article>
      <article data-plan="growth" class="fit">
        <h3>Growth</h3>
        <p class="price"><b><?= e($lpBdPrice) ?></b> <?= e($lpPer) ?></p>
        <ul>
          <?php if ($lpSave > 0): ?><li>Save <?= $lpSave ?>% on <?= $lpSeats ?> seats</li><?php endif; ?>
          <li>Up to <?= $lpSeats ?> staff, <?= e($lpEffSeat) ?> each</li>
          <li>Everything in Starter</li>
          <li>Automatic replies and opening hours</li>
          <li>Reports on reply speed and workload</li>
          <li>Send chats to the right team or branch</li>
          <li>F&amp;B ordering, switched on for you</li>
        </ul>
        <a class="btn btn-quiet" href="/register.php?plan=growth">Set up Growth free</a>
      </article>
      <article data-plan="enterprise">
        <h3>Enterprise</h3>
        <p class="price"><b><?= e($lpBdPrice) ?></b> + <?= e($lpExtra) ?> per extra staff</p>
        <ul>
          <li><?= $lpSeats ?> staff, then add as many as you need</li>
          <li>Several WhatsApp numbers</li>
          <li>Everything in Growth</li>
          <li>Priority support</li>
        </ul>
        <a class="btn btn-quiet" href="/register.php?plan=enterprise">Set up Enterprise free</a>
      </article>
    </div>
    <p class="sub">Setting up is free, and you pay once you go live. Every plan can broadcast to <?= number_format($bcFree) ?> recipients a month at no charge, or <?= number_format($bcPaid) ?> for <?= e($bcPrice) ?> a month. Before you broadcast, see <a href="#connect">which connection to use</a>. <?= e(public_ai_cost_text('short')) ?> <a href="/pricing.php">See full pricing</a></p>
  </div>
</section>

<section class="honest" id="connect">
  <div class="wrap">
    <h2>Two ways to connect WhatsApp</h2>
    <p class="sub">Know the difference before you start.</p>
    <div class="two">
      <article>
        <h3>Scan a QR code</h3>
        <p>Best for answering customers who message you. It takes a few minutes and you keep using the WhatsApp app on your phone.</p>
        <p>This is not an official WhatsApp method. WhatsApp can restrict or ban a number, and sending bulk messages raises that risk. Message only people who know you, and start small.</p>
      </article>
      <article>
        <h3>Meta's official WhatsApp API</h3>
        <p>Best for regular broadcasts and larger teams. It is the route Meta supports for business messaging.</p>
        <p>It takes longer to set up, promotions need message templates approved by Meta, and Meta charges for messages separately. Ask us and we will help you set it up.</p>
      </article>
    </div>
    <p class="fine">AiServe is not affiliated with or endorsed by Meta or WhatsApp.</p>
  </div>
</section>

<section id="questions" class="wrap faq">
  <h2>Good questions</h2>
  <div>
    <?php foreach ($faqs as [$q, $a]): ?>
    <details><summary><?= e($q) ?></summary><p><?= e($a) ?></p></details>
    <?php endforeach; ?>
  </div>
</section>

<section class="last">
  <div class="wrap">
    <h2>Your next customer might text tonight</h2>
    <p>Set up free, link your number and see your own chats in one place. You pay once you go live.</p>
    <p class="actions">
      <a class="btn" href="/register.php">Set up free</a>
      <?php if ($contact['whatsapp_url'] !== ''): ?>
      <a class="btn btn-line" href="<?= e($contact['whatsapp_url']) ?>" target="_blank" rel="noopener">Ask us on WhatsApp</a>
      <?php elseif ($contact['email'] !== ''): ?>
      <a class="btn btn-line" href="mailto:<?= e($contact['email']) ?>">Email <?= e($contact['email']) ?></a>
      <?php endif; ?>
    </p>
  </div>
</section>
</main>

<footer>
  <div class="wrap">
    <p>&copy; <?= e((string)$year) ?> <?= e(APP_NAME) ?></p>
    <nav aria-label="Footer">
      <a href="/login.php">Sign in</a>
      <a href="/pricing.php">Pricing</a>
      <a href="/terms.php">Terms</a>
      <a href="/privacy.php">Privacy</a>
      <a href="/disclaimer.php">Disclaimer</a>
      <a href="/refund.php">Refunds</a>
    </nav>
    <?php public_contact_footer(); ?>
  </div>
</footer>

<?php public_whatsapp_button(); ?>
<?php cookie_notice(); ?>
<script type="application/json" id="demo-data"><?= json_encode($demo, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= e(asset_url('/assets/js/landing.js')) ?>" defer></script>
<script src="<?= e(asset_url('/assets/js/pwa.js')) ?>" defer></script>
</body>
</html>
