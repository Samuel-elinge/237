<?php
/** /data-deletion — public instructions for removing social / website analytics connections and stored data (required by Meta, TikTok and Google app settings). */
require_once __DIR__ . '/includes/config.php';
$pageTitle = t('Data Deletion — 237Biz', 'Suppression des données — 237Biz');
$pageDesc  = t('How to disconnect Facebook, Instagram, TikTok or Google accounts from 237Biz and have your data deleted.', 'Comment déconnecter vos comptes Facebook, Instagram, TikTok ou Google de 237Biz et faire supprimer vos données.');
require_once __DIR__ . '/includes/header.php';
?>
<style>
.legal-wrap { max-width:820px; margin:0 auto; padding:60px 24px 80px; }
.legal-wrap h1 { font-family:'Fraunces',serif; font-weight:900; font-size:clamp(1.8rem,4vw,2.5rem); margin-bottom:8px; }
.legal-wrap h2 { font-family:'Fraunces',serif; font-weight:700; font-size:1.15rem; color:#fff; margin:36px 0 10px; }
.legal-wrap p, .legal-wrap li { font-size:14.5px; color:rgba(255,255,255,0.7); line-height:1.8; }
.legal-wrap ul, .legal-wrap ol { padding-left:22px; margin:10px 0; display:flex; flex-direction:column; gap:6px; }
.legal-wrap a { color:#00A878; }
</style>
<div class="legal-wrap">
  <div style="margin-bottom:12px;"><a href="<?= SITE_URL ?>/" style="font-size:13px;color:rgba(255,255,255,0.45);text-decoration:none;">← <?= t('Home','Accueil') ?></a></div>
  <h1><?= t('Data Deletion', 'Suppression des données') ?></h1>
  <p><?= t('Business owners can connect their Facebook Page, Instagram professional account, TikTok account and Google Analytics / Search Console to 237Biz to see read-only performance figures. You can disconnect at any time and ask us to delete the data we hold.', 'Les propriétaires d\'entreprise peuvent connecter leur Page Facebook, leur compte professionnel Instagram, leur compte TikTok et Google Analytics / Search Console à 237Biz pour consulter des statistiques en lecture seule. Vous pouvez vous déconnecter à tout moment et demander la suppression des données que nous détenons.') ?></p>

  <h2><?= t('1. Disconnect an account yourself', '1. Déconnecter un compte vous-même') ?></h2>
  <ol>
    <li><?= t('Sign in to 237Biz and open', 'Connectez-vous à 237Biz et ouvrez') ?> <a href="<?= SITE_URL ?>/social-accounts"><?= t('Social accounts', 'Comptes sociaux') ?></a>.</li>
    <li><?= t('Choose the business, then click Disconnect next to the account.', 'Choisissez l\'entreprise, puis cliquez sur Déconnecter à côté du compte.') ?></li>
    <li><?= t('Our stored access token is erased immediately and we stop requesting data.', 'Notre jeton d\'accès enregistré est effacé immédiatement et nous cessons de demander des données.') ?></li>
  </ol>
  <p><?= t('You can also remove 237Biz from your Facebook settings (Settings → Business Integrations) or your Google account permissions page. We will then be unable to retrieve any further data.', 'Vous pouvez aussi retirer 237Biz depuis vos paramètres Facebook (Paramètres → Intégrations professionnelles) ou la page des autorisations de votre compte Google. Nous ne pourrons alors plus récupérer de données.') ?></p>

  <h2><?= t('2. Ask us to delete the data we stored', '2. Nous demander de supprimer les données enregistrées') ?></h2>
  <p><?= t('Email', 'Écrivez à') ?> <a href="mailto:admin@237biz.net?subject=Data%20deletion%20request">admin@237biz.net</a> <?= t('from the address on your 237Biz account, naming the business and the accounts concerned. We will delete the following within 30 days and confirm by email:', 'depuis l\'adresse de votre compte 237Biz, en indiquant l\'entreprise et les comptes concernés. Nous supprimerons ce qui suit sous 30 jours et vous le confirmerons par email :') ?></p>
  <ul>
    <li><?= t('The connected account record and any access tokens.', 'L\'enregistrement du compte connecté et tous les jetons d\'accès.') ?></li>
    <li><?= t('Stored follower, reach, engagement, post and website-traffic figures retrieved from that account.', 'Les chiffres d\'abonnés, de portée, d\'engagement, de publications et de trafic web récupérés depuis ce compte.') ?></li>
  </ul>
  <p><?= t('Until deletion is requested, figures already retrieved are kept after a disconnect so past performance can still be compared.', 'Tant qu\'une suppression n\'est pas demandée, les chiffres déjà récupérés sont conservés après la déconnexion afin de comparer les performances passées.') ?></p>

  <h2><?= t('3. Delete your whole 237Biz account', '3. Supprimer tout votre compte 237Biz') ?></h2>
  <p><?= t('Use the same email address to request deletion of your account and listings. See our', 'Utilisez la même adresse email pour demander la suppression de votre compte et de vos annonces. Consultez notre') ?> <a href="<?= SITE_URL ?>/privacy-policy"><?= t('Privacy Policy', 'Politique de confidentialité') ?></a>.</p>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
