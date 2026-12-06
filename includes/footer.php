<?php // includes/footer.php ?>
<footer id="site-footer" style="background:#05160A;border-top:1px solid rgba(255,255,255,0.07);margin-top:0;">

  <!-- Main footer grid -->
  <div class="container" style="padding-top:56px;padding-bottom:40px;">
    <div style="display:grid;grid-template-columns:1.6fr 1fr 1fr 1fr 1fr;gap:40px;flex-wrap:wrap;">

      <!-- Brand column -->
      <div>
        <a href="<?= SITE_URL ?>/" style="text-decoration:none;display:inline-flex;align-items:baseline;gap:1px;margin-bottom:12px;">
          <span style="font-family:'Fraunces',serif;font-weight:900;font-size:1.5rem;color:#fcd116;">237</span><span style="font-family:'Fraunces',serif;font-weight:900;font-size:1.5rem;color:#fff;">Biz</span><span style="font-size:0.65rem;color:rgba(255,255,255,0.35);margin-left:1px;">.net</span>
        </a>
        <p style="font-size:13.5px;color:rgba(255,255,255,0.55);line-height:1.65;margin-bottom:16px;max-width:220px;">
          <?= t('Cameroon\'s Business Hub — Discover. Connect. Grow.','Le Hub des Entreprises du Cameroun — Découvrez. Connectez. Grandissez.') ?>
        </p>
        <!-- Language toggle -->
        <div style="display:flex;gap:0;border-radius:8px;overflow:hidden;border:1px solid rgba(255,255,255,0.1);display:inline-flex;margin-bottom:18px;">
          <a href="?lang=en" style="padding:6px 14px;font-size:12px;font-weight:700;text-decoration:none;<?= lang()==='en'?'background:rgba(0,168,120,0.25);color:#00A878;':'color:rgba(255,255,255,0.45);' ?>">EN</a>
          <a href="?lang=fr" style="padding:6px 14px;font-size:12px;font-weight:700;text-decoration:none;<?= lang()==='fr'?'background:rgba(0,168,120,0.25);color:#00A878;':'color:rgba(255,255,255,0.45);' ?>">FR</a>
        </div>
        <div style="font-size:12px;color:rgba(255,255,255,0.3);">
          <?= t('Powered by','Propulsé par') ?>
          <a href="https://maroonhosting.com" target="_blank" rel="noopener" style="color:rgba(255,255,255,0.45);text-decoration:none;margin-left:3px;">Maroon Hosting</a>
        </div>
      </div>

      <!-- Discover -->
      <div>
        <div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:#00A878;margin-bottom:14px;">
          🔍 <?= t('Discover','Découvrir') ?>
        </div>
        <?php foreach ([
          [SITE_URL.'/listings',                    t('Browse Businesses','Toutes les Entreprises')],
          [SITE_URL.'/listings?sort=featured',      t('Featured Businesses','Entreprises Vedettes')],
          [SITE_URL.'/listings?verified=1',         t('Verified Businesses','Entreprises Vérifiées')],
          [SITE_URL.'/locations',                   t('Browse by City','Parcourir par Ville')],
          [SITE_URL.'/listings',                    t('Browse by Category','Parcourir par Catégorie')],
          [SITE_URL.'/reviews',                     t('Customer Reviews','Avis Clients')],
          [SITE_URL.'/blog',                         t('Blog','Blog')],
        ] as [$url,$label]): ?>
        <a href="<?= $url ?>" style="display:block;font-size:13px;color:rgba(255,255,255,0.55);text-decoration:none;padding:4px 0;transition:color .15s;line-height:1.5;" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.55)'"><?= $label ?></a>
        <?php endforeach; ?>
      </div>

      <!-- Business Hub -->
      <div>
        <div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:#fcd116;margin-bottom:14px;">
          💼 <?= t('Business Hub','Business Hub') ?>
        </div>
        <?php foreach ([
          [SITE_URL.'/business-hub',                t('Why 237Biz?','Pourquoi 237Biz ?')],
          [SITE_URL.'/add-listing',                 t('List Your Business','Lister votre Entreprise')],
          [SITE_URL.'/claim-listing',               t('Claim Your Business','Revendiquer votre Entreprise')],
          [SITE_URL.'/business-listing',            t('Featured Listings','Annonces Vedettes')],
          [SITE_URL.'/online-presence',             t('Website & Online Presence','Site Web & Présence')],
          [SITE_URL.'/services',                    t('Business Solutions','Solutions Entreprises')],
          [SITE_URL.'/help',                        t('Help Centre','Centre d\'Aide')],
        ] as [$url,$label]): ?>
        <a href="<?= $url ?>" style="display:block;font-size:13px;color:rgba(255,255,255,0.55);text-decoration:none;padding:4px 0;transition:color .15s;line-height:1.5;" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.55)'"><?= $label ?></a>
        <?php endforeach; ?>
      </div>

      <!-- Work With Us -->
      <div>
        <div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:#fcd116;margin-bottom:14px;">
          💰 <?= t('Work With Us','Travaillez avec Nous') ?>
        </div>
        <?php foreach ([
          [SITE_URL.'/join?path=agent',          t('Become an Affiliate','Devenez Affilié')],
          [SITE_URL.'/join?path=creator',        t('Become a Creator','Devenez Créateur')],
          [SITE_URL.'/join?path=growth_partner', t('Growth Partner','Partenaire de Croissance')],
          [SITE_URL.'/join',                     t('See All Opportunities','Toutes les Opportunités')],
          [SITE_URL.'/agent/dashboard',          t('Affiliate Login','Connexion Affilié')],
          [SITE_URL.'/creator/dashboard',        t('Creator Login','Connexion Créateur')],
          [SITE_URL.'/partner/dashboard',        t('Partner Login','Connexion Partenaire')],
        ] as [$url,$label]): ?>
        <a href="<?= $url ?>" style="display:block;font-size:13px;color:rgba(255,255,255,0.55);text-decoration:none;padding:4px 0;transition:color .15s;line-height:1.5;" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.55)'"><?= $label ?></a>
        <?php endforeach; ?>
      </div>

      <!-- Account -->
      <div>
        <div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:rgba(255,255,255,0.5);margin-bottom:14px;">
          👤 <?= t('Account','Compte') ?>
        </div>
        <?php foreach ([
          [SITE_URL.'/join',          t('Join 237Biz','Rejoindre 237Biz')],
          [SITE_URL.'/suggest-business', t('Suggest a Business','Suggérer une Entreprise')],
          [SITE_URL.'/login',         t('Sign In','Connexion')],
          [SITE_URL.'/dashboard',     t('My Dashboard','Mon Tableau de bord')],
          [SITE_URL.'/analytics',     t('Analytics','Analytiques')],
          [SITE_URL.'/manage-bookings', t('Bookings','Réservations')],
          [SITE_URL.'/add-listing',   t('Add Listing','Ajouter une Annonce')],
        ] as [$url,$label]): ?>
        <a href="<?= $url ?>" style="display:block;font-size:13px;color:rgba(255,255,255,0.55);text-decoration:none;padding:4px 0;transition:color .15s;line-height:1.5;" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.55)'"><?= $label ?></a>
        <?php endforeach; ?>
      </div>

    </div>
  </div>

  <!-- City links strip -->
  <div style="border-top:1px solid rgba(255,255,255,0.06);padding:16px 0;">
    <div class="container">
      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-size:12.5px;">
        <span style="color:rgba(255,255,255,0.3);font-weight:600;margin-right:4px;">📍</span>
        <?php
        $cities = [
          'limbe'      => 'Limbe',
          'buea'       => 'Buea',
          'tiko'       => 'Tiko',
          'kumba'      => 'Kumba',
          'douala'     => 'Douala',
          'yaounde'    => 'Yaoundé',
          'bafoussam'  => 'Bafoussam',
          'bamenda'    => 'Bamenda',
          'garoua'     => 'Garoua',
          'maroua'     => 'Maroua',
          'ngaoundere' => 'Ngaoundéré',
          'bertoua'    => 'Bertoua',
        ];
        $cityLinks = [];
        foreach ($cities as $slug => $name) {
            $cityLinks[] = '<a href="' . SITE_URL . '/location/' . $slug . '" style="color:rgba(255,255,255,0.4);text-decoration:none;transition:color .15s;" onmouseover="this.style.color=\'#00A878\'" onmouseout="this.style.color=\'rgba(255,255,255,0.4)\'">' . $name . '</a>';
        }
        echo implode(' <span style="color:rgba(255,255,255,0.15);">·</span> ', $cityLinks);
        ?>
        <span style="color:rgba(255,255,255,0.15);">·</span>
        <a href="<?= SITE_URL ?>/locations" style="color:#00A878;font-weight:700;text-decoration:none;font-size:12px;"><?= t('All Cities →','Toutes les villes →') ?></a>
      </div>
    </div>
  </div>

  <!-- Bottom bar -->
  <div style="border-top:1px solid rgba(255,255,255,0.06);padding:16px 0;">
    <div class="container" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
      <p style="font-size:12px;color:rgba(255,255,255,0.3);margin:0;">
        © <?= date('Y') ?> 237Biz.net — <?= t('Cameroon\'s Business Hub','Le Hub des Entreprises du Cameroun') ?>
      </p>
      <div style="display:flex;gap:16px;flex-wrap:wrap;">
        <?php foreach ([
          [SITE_URL.'/privacy-policy',  t('Privacy Policy','Politique de Confidentialité')],
          [SITE_URL.'/terms',           t('Terms of Use','Conditions d\'Utilisation')],
          [SITE_URL.'/help',            t('Help','Aide')],
          [SITE_URL.'/contact',         t('Contact','Contact')],
        ] as [$url,$label]): ?>
        <a href="<?= $url ?>" style="font-size:12px;color:rgba(255,255,255,0.3);text-decoration:none;transition:color .15s;" onmouseover="this.style.color='rgba(255,255,255,0.6)'" onmouseout="this.style.color='rgba(255,255,255,0.3)'"><?= $label ?></a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

</footer>

<?php
// Google Analytics 4 (measurement ID G-G6R3FVM5SS) — loads only after the visitor accepts analytics cookies.
$__ga4 = 'G-G6R3FVM5SS';
$__consent = $_COOKIE['analytics_consent'] ?? '';
?>
<?php if ($__consent === '1'): ?>
<script async src="https://www.googletagmanager.com/gtag/js?id=<?= $__ga4 ?>"></script>
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','<?= $__ga4 ?>');</script>
<?php endif; ?>
<?php if ($__consent !== '1' && $__consent !== '0'): ?>
<div id="cookie-banner" role="dialog" aria-label="<?= t('Cookie choices','Choix des cookies') ?>" style="position:fixed;left:0;right:0;bottom:0;z-index:9999;background:#0f1f16;color:#e8efe9;border-top:1px solid rgba(255,255,255,.12);padding:14px 16px;display:flex;gap:12px;align-items:center;justify-content:center;flex-wrap:wrap;font-size:14px;">
  <span style="max-width:640px;"><?= t('We use analytics cookies to understand how 237Biz is used. They are off unless you accept.','Nous utilisons des cookies analytiques pour comprendre l\'usage de 237Biz. Ils sont désactivés sauf si vous acceptez.') ?> <a href="<?= SITE_URL ?>/privacy-policy" style="color:#7ddba0;"><?= t('Privacy Policy','Politique de Confidentialité') ?></a></span>
  <span style="display:flex;gap:8px;">
    <button type="button" id="cookie-decline" style="padding:8px 16px;border-radius:8px;border:1px solid rgba(255,255,255,.3);background:transparent;color:inherit;cursor:pointer;"><?= t('Decline','Refuser') ?></button>
    <button type="button" id="cookie-accept" style="padding:8px 16px;border-radius:8px;border:0;background:#00a86b;color:#fff;font-weight:600;cursor:pointer;"><?= t('Accept','Accepter') ?></button>
  </span>
</div>
<script>
(function(){
  var b=document.getElementById('cookie-banner');
  function set(v){document.cookie='analytics_consent='+v+'; max-age=31536000; path=/; SameSite=Lax; Secure';b.remove();}
  document.getElementById('cookie-decline').onclick=function(){set('0');};
  document.getElementById('cookie-accept').onclick=function(){
    set('1');
    var s=document.createElement('script');s.async=true;s.src='https://www.googletagmanager.com/gtag/js?id=<?= $__ga4 ?>';document.head.appendChild(s);
    window.dataLayer=window.dataLayer||[];window.gtag=function(){dataLayer.push(arguments);};gtag('js',new Date());gtag('config','<?= $__ga4 ?>');
  };
})();
</script>
<?php endif; ?>
<script src="<?= SITE_URL ?>/assets/js/main.js"></script>
<?= $extraScripts ?? '' ?>
</body>
</html>
