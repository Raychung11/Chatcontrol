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
  <link rel="stylesheet" href="<?= e(asset_url('/assets/css/landing.css')) ?>">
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
      <h1>Stop losing sales in WhatsApp</h1>
      <p class="lede">Let your whole team answer one WhatsApp number. AI prepares answers from your own price list and FAQ, your staff close the sale, and you see every chat.</p>
      <p class="actions">
        <a class="btn" href="/register.php">Set up free</a>
        <a class="btn btn-line" href="#plans">See prices</a>
      </p>
      <p class="fine">Plans from <?= e($lpStPrice) ?> <?= e($lpPer) ?> once you go live. Keep your number. No yearly contract.</p>
    </div>

    <figure class="story">
      <div class="phone">
        <div class="phone-top"><b>Customer</b><span>New enquiry</span></div>
        <div class="chat">
          <p class="time">10:42 PM, shop closed</p>
          <p class="in">Hi, ada baju kurung saiz M? Boleh pos ke Penang?</p>
          <p class="out ai"><small>AI reply, from your price list</small>Ada, saiz M ready stock, RM 89. Pos ke Penang RM 8. Nak kami simpankan satu?</p>
          <p class="in">Boleh! Macam mana nak bayar?</p>
          <p class="time">9:03 AM, Aina takes the chat</p>
          <p class="out"><small>Aina, Sales</small>Selamat pagi! Saya dah simpankan. Ini cara bayar ya.</p>
          <p class="in">Ok dah transfer</p>
        </div>
      </div>
      <figcaption>Example chat, with AI set to answer by itself</figcaption>
    </figure>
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

<section id="gain" class="wrap">
  <h2>What changes for your business</h2>
  <div class="gains">
    <?php
    $gains = [
      ['An enquiry at 10 PM waits until morning.',
       'Customers get an answer while they are still interested',
       'Let the AI reply by itself after hours or when the shop is busy. Your team carries on from there.'],
      ['The business WhatsApp lives on one staff\'s phone.',
       'The chats belong to the company',
       'Everyone works from one inbox on one number. When someone leaves, remove their login. The customers and chats stay with you.'],
      ['Two staff quote the same customer different prices.',
       'One customer, one person in charge',
       'Each chat has a name on it, so the team knows who is replying. Internal notes keep the details together.'],
      ['Staff type "berapa harga?" answers all day.',
       'Less typing, more selling',
       'Replies are drafted from your price list, menu or FAQ. New staff can answer like your best one.'],
      ['You find out about slow replies from an angry customer.',
       'You see it before the customer complains',
       'Check who is still waiting, how fast each person replies and what customers keep asking about.'],
      ['Old enquiries sink to the bottom and are forgotten.',
       'Past enquiries become repeat business',
       'Tag customers by what they wanted, then send that group your next offer.'],
    ];
    foreach ($gains as [$before, $title, $body]): ?>
    <article>
      <p class="before"><?= e($before) ?></p>
      <h3><?= e($title) ?></h3>
      <p><?= e($body) ?></p>
    </article>
    <?php endforeach; ?>
  </div>
</section>

<section class="calc">
  <div class="wrap">
    <div>
      <h2>What are slow replies costing you?</h2>
      <p>Put in your own numbers. The ones shown are only an example.</p>
      <form id="calc" onsubmit="return false">
        <label for="c-missed">Enquiries answered late or missed each week
          <input id="c-missed" type="number" inputmode="numeric" min="0" max="9999" value="5"></label>
        <label for="c-buy">Out of 10 of those, how many might have bought?
          <input id="c-buy" type="number" inputmode="numeric" min="0" max="10" value="2"></label>
        <label for="c-order">Your average sale (<?= e($lpCur) ?>)
          <input id="c-order" type="number" inputmode="decimal" min="0" max="999999" value="80"></label>
      </form>
    </div>
    <div class="result" aria-live="polite">
      <p>Sales at risk each month</p>
      <p class="big"><?= e($lpCur) ?> <span id="c-lost">347</span></p>
      <p id="c-cover" data-price="<?= e((string)$lp['bundle_price']) ?>" data-cur="<?= e($lpCur) ?>">Winning back 2 sales a month would cover the <?= e($lpBdPrice) ?> team plan.</p>
      <p class="fine">An estimate from your numbers, not a promise. AI usage is extra.</p>
    </div>
  </div>
</section>

<section id="how" class="wrap">
  <h2>Start with the number you already have</h2>
  <ol class="steps">
    <li><h3>Create your workspace</h3><p>Your company name, your email and a password. It is free to set up and look around.</p></li>
    <li><h3>Link WhatsApp</h3><p>Scan a QR code from your business phone, the same way you link WhatsApp Web. New messages then arrive in your inbox.</p></li>
    <li><h3>Add your price list and team</h3><p>Upload a PDF, Word file or FAQ for the AI to answer from. Invite your staff and choose how much the AI does by itself.</p></li>
  </ol>
</section>

<section class="who">
  <div class="wrap">
    <h2>Built for businesses that sell on WhatsApp</h2>
    <dl>
      <div><dt>Restaurants and cafes</dt><dd>Customers order by WhatsApp or a table QR code. AI turns the message into an order your kitchen can print.</dd></div>
      <div><dt>Shops and online sellers</dt><dd>Price, stock and postage questions get a ready answer, so staff spend their time on orders.</dd></div>
      <div><dt>Clinics and salons</dt><dd>The chat can collect the service, date, name and phone number. Your front desk only has to confirm.</dd></div>
      <div><dt>Property and showrooms</dt><dd>Send new leads to the right branch and share them fairly between your salespeople.</dd></div>
      <div><dt>Tuition and services</dt><dd>Fees, schedule and location are answered from your own brochure. Staff handle the serious enquiries.</dd></div>
      <div><dt>Several outlets</dt><dd>Each branch has its own team and leads. You compare how they perform in one report.</dd></div>
    </dl>
  </div>
</section>

<section id="plans" class="wrap">
  <h2>A whole team for <?= e($lpBdPrice) ?> a month</h2>
  <p class="sub">That is <?= e($lpEffSeat) ?> per person with <?= $lpSeats ?> staff. Start free, and pay once you go live.</p>
  <div class="plans">
    <article>
      <h3>Starter</h3>
      <p class="price"><b><?= e($lpStPrice) ?></b> <?= e($lpPer) ?></p>
      <p class="for">For a small team getting organised</p>
      <ul>
        <li>Up to <?= (int)$lp['starter_seats'] ?> staff</li>
        <li>1 WhatsApp number</li>
        <li>Shared inbox, notes and tags</li>
        <li>AI drafts from your price list and FAQ</li>
        <li>Web chat for your site, with QR code</li>
      </ul>
      <a class="btn btn-quiet" href="/register.php?plan=starter">Set up Starter free</a>
    </article>
    <article class="best">
      <p class="tag"><?= $lpSave > 0 ? 'Best value, save ' . $lpSave . '%' : 'Best value' ?></p>
      <h3>Growth</h3>
      <p class="price"><b><?= e($lpBdPrice) ?></b> <?= e($lpPer) ?></p>
      <p class="for">For teams that sell on WhatsApp every day</p>
      <ul>
        <li>Up to <?= $lpSeats ?> staff</li>
        <li>Everything in Starter</li>
        <li>Automatic replies and opening hours</li>
        <li>Reports on reply speed and workload</li>
        <li>Send chats to the right team or branch</li>
        <li>F&amp;B ordering, switched on for you</li>
      </ul>
      <a class="btn" href="/register.php?plan=growth">Set up Growth free</a>
    </article>
    <article>
      <h3>Enterprise</h3>
      <p class="price"><b><?= e($lpBdPrice) ?></b> + <?= e($lpExtra) ?> per extra staff</p>
      <p class="for">For several brands, numbers or outlets</p>
      <ul>
        <li><?= $lpSeats ?> staff, then add as many as you need</li>
        <li>Several WhatsApp numbers</li>
        <li>Everything in Growth</li>
        <li>Priority support</li>
      </ul>
      <a class="btn btn-quiet" href="/register.php?plan=enterprise">Set up Enterprise free</a>
    </article>
  </div>
  <p class="sub">Every plan can broadcast to <?= number_format($bcFree) ?> recipients a month at no charge, or <?= number_format($bcPaid) ?> for <?= e($bcPrice) ?> a month. Before you broadcast, see <a href="#connect">which connection to use</a>. <?= e(public_ai_cost_text('short')) ?> <a href="/pricing.php">See full pricing</a></p>
</section>

<section class="honest" id="connect">
  <div class="wrap">
    <h2>Two ways to connect WhatsApp</h2>
    <p class="sub">Choose by how you use it. We would rather you know the difference before you start.</p>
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
  <h2>Questions owners ask</h2>
  <div>
    <?php foreach ($faqs as [$q, $a]): ?>
    <details><summary><?= e($q) ?></summary><p><?= e($a) ?></p></details>
    <?php endforeach; ?>
  </div>
</section>

<section class="last">
  <div class="wrap">
    <h2>Your next enquiry could come tonight</h2>
    <p>Set up your inbox, link your number and see your own chats in it. You pay only once you go live.</p>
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
<script>
(function () {
  var ids = ['c-missed', 'c-buy', 'c-order'], cover = document.getElementById('c-cover');
  function val(id) {
    var el = document.getElementById(id), n = parseFloat(el.value);
    return isFinite(n) ? Math.min(Math.max(n, 0), parseFloat(el.max)) : 0;
  }
  function show() {
    var order = val('c-order'), price = parseFloat(cover.dataset.price), cur = cover.dataset.cur;
    var lost = val('c-missed') * 52 / 12 * val('c-buy') / 10 * order;
    document.getElementById('c-lost').textContent = Math.round(lost).toLocaleString('en-MY');
    var n = order > 0 ? Math.ceil(price / order) : 0;
    cover.textContent = n > 0
      ? 'Winning back ' + n + (n === 1 ? ' sale' : ' sales') + ' a month would cover the ' + cur + ' ' + price + ' team plan.'
      : 'Add your average sale to compare it with the ' + cur + ' ' + price + ' team plan.';
  }
  ids.forEach(function (id) { document.getElementById(id).addEventListener('input', show); });
  show();
})();
</script>
<script src="<?= e(asset_url('/assets/js/pwa.js')) ?>" defer></script>
</body>
</html>
