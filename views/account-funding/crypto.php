<?php
$pageTitle = 'Crypto Deposit - ' . getSiteName();
require_once __DIR__ . '/../../includes/head.php';
require_once __DIR__ . '/../../includes/sidebar.php';
require_once __DIR__ . '/../../includes/restricted-banner.php';
$cryptoType = strtoupper((string)$wallet['crypto_type']);
?>
<style>
.deposit-wrap{max-width:760px;margin:0 auto;padding:28px 18px}.deposit-card{background:#fff;border:1px solid #e2e8f0;border-radius:18px;padding:28px;box-shadow:0 8px 28px #0f172a12}.deposit-card h1{margin:0 0 8px;color:#0f2744}.deposit-muted{color:#64748b}.deposit-box{border:1px solid #dbe4ef;border-radius:12px;padding:15px;margin:18px 0}.deposit-box label{display:block;color:#64748b;font-size:13px;margin-bottom:6px}.deposit-address{font-family:monospace;overflow-wrap:anywhere;font-weight:700}.deposit-form label{display:block;font-weight:650;margin:14px 0 7px}.deposit-form input{box-sizing:border-box;width:100%;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit}.deposit-btn{border:0;border-radius:9px;padding:12px 16px;background:#12345a;color:#fff;font-weight:700;cursor:pointer;margin-top:14px}.deposit-alert{padding:12px;border-radius:9px;margin:12px 0;background:#eff6ff;color:#1e40af}
</style>
<main class="deposit-wrap"><section class="deposit-card">
  <h1><?php echo htmlspecialchars($wallet['label'] ?: $cryptoType); ?> deposit</h1>
  <p class="deposit-muted">Send the crypto payment to the admin managed wallet below. The account will be credited after an admin verifies the transaction.</p>
  <?php if (!empty($_SESSION['success'])): ?><div class="deposit-alert"><?php echo htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?></div><?php endif; ?>
  <?php if (!empty($_SESSION['error'])): ?><div class="deposit-alert" style="background:#fff7ed;color:#9a3412"><?php echo htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?></div><?php endif; ?>
  <div class="deposit-box"><label>Asset</label><strong><?php echo htmlspecialchars($cryptoType); ?></strong></div>
  <?php if (!empty($wallet['network'])): ?><div class="deposit-box"><label>Network</label><strong><?php echo htmlspecialchars($wallet['network']); ?></strong></div><?php endif; ?>
  <div class="deposit-box"><label>Wallet address</label><div class="deposit-address" id="depositWalletAddress"><?php echo htmlspecialchars($wallet['wallet_address']); ?></div><button class="deposit-btn" type="button" onclick="navigator.clipboard.writeText(document.getElementById('depositWalletAddress').textContent)">Copy address</button></div>
  <div class="deposit-box"><label>Deposit amount</label><strong><?php echo formatCurrency($funding['amount'], getSiteDefaultCurrency(), getSiteDefaultCurrency()); ?></strong></div>
  <?php if ($funding['status'] === 'pending' && empty($funding['crypto_tx_hash'])): ?>
  <form class="deposit-form" method="post" action="<?php echo SITE_URL; ?>/add-money/crypto/<?php echo (int)$funding['id']; ?>">
    <input type="hidden" name="csrf_token" value="<?php echo Security::generateCSRFToken(); ?>">
    <label for="txHash">Transaction hash</label><input id="txHash" name="tx_hash" maxlength="255" required placeholder="Paste your transaction hash">
    <button class="deposit-btn" type="submit">Submit payment for review</button>
  </form>
  <?php else: ?><div class="deposit-alert">Request status: <?php echo htmlspecialchars(ucfirst($funding['status'])); ?>. You can track the review in Transactions.</div><?php endif; ?>
</section></main>
