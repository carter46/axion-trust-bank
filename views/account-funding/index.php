<?php
$pageTitle = 'Add Money - ' . getSiteName();
require_once __DIR__ . '/../../includes/head.php';
require_once __DIR__ . '/../../includes/sidebar.php';
require_once __DIR__ . '/../../includes/restricted-banner.php';
$usableAccounts = [];
foreach ($accounts as $account) {
    if (($account['status'] ?? '') === 'closed') continue;
    $account['funds_temporarily_frozen'] = (!empty($account['funds_frozen']) && (empty($account['funds_frozen_until']) || strtotime($account['funds_frozen_until']) > time())) || ($account['status'] ?? '') !== 'active';
    $usableAccounts[] = $account;
}
$cryptoLabels = ['btc'=>'Bitcoin','eth'=>'Ethereum','usdt'=>'Tether','usdc'=>'USD Coin','ltc'=>'Litecoin','bnb'=>'Binance Coin','ada'=>'Cardano','sol'=>'Solana','xrp'=>'Ripple','doge'=>'Dogecoin','matic'=>'Polygon','trx'=>'Tron'];
?>
<style>
.funding-wrap{max-width:850px;margin:0 auto;padding:28px 18px}.funding-card{background:#fff;border:1px solid #e2e8f0;border-radius:18px;padding:26px;box-shadow:0 8px 28px #0f172a12}.funding-card h1{margin:0 0 8px;color:#0f2744}.funding-muted{color:#64748b;margin:0 0 22px}.funding-field{margin:16px 0}.funding-field label{display:block;font-weight:650;margin-bottom:7px}.funding-field input,.funding-field select{width:100%;box-sizing:border-box;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit}.funding-submit{width:100%;padding:13px;border:0;border-radius:10px;background:#12345a;color:#fff;font-weight:700;font-size:15px;cursor:pointer}.funding-note{padding:12px;background:#f1f5f9;border-radius:9px;color:#475569;font-size:13px}.funding-alert{background:#fff7ed;color:#9a3412;padding:12px;border-radius:9px;margin-bottom:16px}.funding-method-note{margin-top:10px}
</style>
<main class="funding-wrap"><section class="funding-card">
  <h1>Add Money</h1><p class="funding-muted">Choose a bank account to fund and select a method. External deposits are reviewed before the balance is credited.</p>
  <?php if (!empty($_SESSION['error'])): ?><div class="funding-alert"><?php echo htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?></div><?php endif; ?>
  <?php if (!$usableAccounts): ?><div class="funding-note">There are no available accounts to fund yet.</div><?php else: ?>
  <form method="post" action="<?php echo SITE_URL; ?>/add-money/fund">
    <input type="hidden" name="csrf_token" value="<?php echo Security::generateCSRFToken(); ?>">
    <div class="funding-field"><label for="fundingAmount">Amount (<?php echo htmlspecialchars($userCurrency); ?>)</label><input id="fundingAmount" name="amount" type="number" min="1" max="1000000" step="0.01" required placeholder="Enter amount"></div>
    <div class="funding-field"><label for="fundingAccount">Deposit into</label><select id="fundingAccount" name="account_id" required><?php foreach ($usableAccounts as $account): ?><option value="<?php echo (int)$account['id']; ?>" data-frozen="<?php echo $account['funds_temporarily_frozen'] ? '1' : '0'; ?>"><?php echo htmlspecialchars(ucfirst($account['account_type'] ?? 'Account') . ' · ' . ($account['account_number'] ?? '')); ?><?php echo $account['funds_temporarily_frozen'] ? ' (funds frozen)' : ''; ?></option><?php endforeach; ?></select></div>
    <div class="funding-field"><label for="fundingMethod">Funding method</label><select id="fundingMethod" name="funding_method" required><option value="bank_transfer">Bank transfer from another bank</option><?php foreach ($wallets as $wallet): $type=strtolower($wallet['crypto_type']); ?><option value="crypto_<?php echo htmlspecialchars($type); ?>"><?php echo htmlspecialchars($wallet['label'] ?: ($cryptoLabels[$type] ?? strtoupper($type))); ?> (<?php echo htmlspecialchars(strtoupper($type)); ?>)</option><?php endforeach; ?></select>
      <?php if (!$wallets): ?><div class="funding-note funding-method-note">Crypto funding is unavailable until an active wallet is added under Admin → Crypto Wallets.</div><?php endif; ?>
    </div>
    <div id="frozenNote" class="funding-alert" style="display:none"></div>
    <div class="funding-note">Bank transfer instructions show this account’s receiving details. Crypto payments use the wallet and network managed by the admin.</div>
    <button class="funding-submit" type="submit" style="margin-top:18px">Continue</button>
  </form><?php endif; ?>
</section></main>
<script>
const fundingAccount=document.getElementById('fundingAccount'), fundingMethod=document.getElementById('fundingMethod'), frozenNote=document.getElementById('frozenNote');
function updateFundingMethod(){if(!fundingAccount||!fundingMethod)return;const frozen=fundingAccount.options[fundingAccount.selectedIndex]?.dataset.frozen==='1';const bank=[...fundingMethod.options].find(o=>o.value==='bank_transfer');if(bank)bank.disabled=frozen;const alternate=[...fundingMethod.options].find(o=>o.value.startsWith('crypto_')&&!o.disabled);if(frozen&&fundingMethod.value==='bank_transfer'&&alternate)fundingMethod.value=alternate.value;frozenNote.style.display=frozen?'block':'none';frozenNote.textContent=alternate?'This account’s funds are frozen. Bank transfer details are hidden; crypto funding is still available.':'This account’s funds are frozen and no crypto wallet is available, so deposits cannot be requested right now.';const submit=document.querySelector('.funding-submit');if(submit&&frozen&&!alternate){submit.disabled=true;submit.textContent='No funding methods available';}else if(submit){submit.disabled=false;submit.textContent='Continue';}}
fundingAccount?.addEventListener('change',updateFundingMethod);updateFundingMethod();
</script>
