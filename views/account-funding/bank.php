<?php
$pageTitle = 'Bank Transfer Details - ' . getSiteName();
require_once __DIR__ . '/../../includes/head.php';
require_once __DIR__ . '/../../includes/sidebar.php';
require_once __DIR__ . '/../../includes/restricted-banner.php';
$siteName = getSiteName();
$bankCurrency = getAccountStoredCurrency($account);
$bankReference = 'AXF-' . str_pad((string)$funding['id'], 8, '0', STR_PAD_LEFT);
$pdfRows = [
    ['Bank', $siteName],
    ['Account holder', (string)($user['full_name'] ?? '')],
    ['Account type', ucfirst((string)($account['account_type'] ?? ''))],
    ['Account number', (string)($account['account_number'] ?? '')],
    ['Deposit amount', formatCurrency($funding['amount'], $bankCurrency, $bankCurrency)],
    ['Payment reference', $bankReference],
];
?>
<style>
.deposit-wrap{max-width:760px;margin:0 auto;padding:28px 18px}.deposit-card{background:#fff;border:1px solid #e2e8f0;border-radius:18px;padding:28px;box-shadow:0 8px 28px #0f172a12}.deposit-card h1{margin:0 0 8px;color:#0f2744}.deposit-muted{color:#64748b}.deposit-details{border:1px solid #dbe4ef;border-radius:12px;margin:22px 0;overflow:hidden}.deposit-row{display:flex;justify-content:space-between;gap:16px;padding:13px 16px;border-bottom:1px solid #e8edf3}.deposit-row:last-child{border-bottom:0}.deposit-row span{color:#64748b}.deposit-row strong{text-align:right;overflow-wrap:anywhere}.deposit-actions{display:flex;gap:10px;flex-wrap:wrap}.deposit-btn{border:0;border-radius:9px;padding:12px 16px;background:#12345a;color:#fff;font-weight:700;cursor:pointer;text-decoration:none}.deposit-btn.secondary{background:#e2e8f0;color:#18324d}.deposit-form{margin-top:22px}.deposit-form label{display:block;font-weight:650;margin:0 0 7px}.deposit-form input{width:100%;box-sizing:border-box;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;margin-bottom:12px}.deposit-alert{padding:12px;border-radius:9px;margin:12px 0;background:#eff6ff;color:#1e40af}
</style>
<main class="deposit-wrap"><section class="deposit-card" id="depositInstructions">
  <h1>Bank transfer details</h1><p class="deposit-muted">Send money from another bank using these simulated receiving details. Include the reference so the deposit can be matched.</p>
  <?php if (!empty($_SESSION['success'])): ?><div class="deposit-alert"><?php echo htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?></div><?php endif; ?>
  <?php if (!empty($_SESSION['error'])): ?><div class="deposit-alert" style="background:#fff7ed;color:#9a3412"><?php echo htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?></div><?php endif; ?>
  <div class="deposit-details">
    <div class="deposit-row"><span>Bank</span><strong><?php echo htmlspecialchars($siteName); ?></strong></div>
    <div class="deposit-row"><span>Account holder</span><strong><?php echo htmlspecialchars($user['full_name'] ?? ''); ?></strong></div>
    <div class="deposit-row"><span>Account type</span><strong><?php echo htmlspecialchars(ucfirst($account['account_type'] ?? '')); ?></strong></div>
    <div class="deposit-row"><span>Account number</span><strong><?php echo htmlspecialchars($account['account_number'] ?? ''); ?></strong></div>
    <div class="deposit-row"><span>Deposit amount</span><strong><?php echo formatCurrency($funding['amount'], $bankCurrency, $bankCurrency); ?></strong></div>
    <div class="deposit-row"><span>Payment reference</span><strong><?php echo htmlspecialchars($bankReference); ?></strong></div>
  </div>
  <p class="deposit-muted" style="font-size:13px">This is a banking simulation. Deposits are not credited until an admin verifies the submitted bank transfer.</p>
  <div class="deposit-actions"><button class="deposit-btn" type="button" onclick="downloadDepositPdf()">Download PDF</button><a class="deposit-btn secondary" href="<?php echo SITE_URL; ?>/add-money">Back to Add Money</a></div>
  <?php if ($funding['status'] === 'pending' && empty($funding['crypto_tx_hash']) && strpos((string)($funding['notes'] ?? ''), 'Bank reference:') === false): ?>
  <form class="deposit-form" method="post" action="<?php echo SITE_URL; ?>/add-money/bank/<?php echo (int)$funding['id']; ?>">
    <input type="hidden" name="csrf_token" value="<?php echo Security::generateCSRFToken(); ?>">
    <label for="bankReference">Bank transfer reference</label><input id="bankReference" name="bank_reference" maxlength="255" required placeholder="Enter the reference from your bank transfer">
    <button class="deposit-btn" type="submit">I sent this transfer</button>
  </form>
  <?php else: ?><div class="deposit-alert">Request status: <?php echo htmlspecialchars(ucfirst($funding['status'])); ?>. You can track the review in Transactions.</div><?php endif; ?>
</section></main>
<script src="<?php echo SITE_URL; ?>/assets/js/jspdf.umd.min.js"></script>
<script>
function downloadDepositPdf(){const {jsPDF}=window.jspdf;const doc=new jsPDF();doc.setFontSize(18);doc.text('Bank transfer instructions',18,22);doc.setFontSize(11);const rows=<?php echo json_encode($pdfRows, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;let y=42;rows.forEach(([label,value])=>{doc.setFont(undefined,'bold');doc.text(label+':',18,y);doc.setFont(undefined,'normal');doc.text(String(value),70,y);y+=12;});doc.setFontSize(9);doc.text('Simulation deposit. Credit is applied after admin verification.',18,y+8);doc.save('bank-transfer-<?php echo rawurlencode($bankReference); ?>.pdf');}
</script>
