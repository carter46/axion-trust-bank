<?php
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/InvestmentFunding.php';
require_once __DIR__ . '/../models/CryptoWallet.php';
require_once __DIR__ . '/../models/JointAccount.php';

class AccountFundingController {
    public function index() {
        requireLogin();
        requireNotRestrictedForFinancialActions();
        $userId = (int)$_SESSION['user_id'];
        $accounts = (new Account())->getUserAccounts($userId);
        $wallets = (new CryptoWallet())->getAll(true);
        $user = (new User())->findById($userId);
        $userCurrency = getUserDisplayCurrency($user);
        include __DIR__ . '/../views/account-funding/index.php';
    }

    public function fund() {
        requireLogin();
        requireNotRestrictedForFinancialActions();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Security::validateCSRFToken($_POST['csrf_token'] ?? '')) {
            $_SESSION['error'] = 'Invalid request. Please try again.';
            redirect('/add-money');
        }
        $userId = (int)$_SESSION['user_id'];
        $accountId = (int)($_POST['account_id'] ?? 0);
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $method = trim((string)($_POST['funding_method'] ?? 'bank_transfer'));
        $account = (new Account())->findById($accountId);
        $access = $account && ((int)$account['user_id'] === $userId || (new JointAccount())->userHasAccess($userId, $accountId));
        if (!$access || ($account['status'] ?? '') === 'closed' || $amount < 1 || $amount > 1000000) {
            $_SESSION['error'] = 'Choose an available account and enter an amount from 1 to 1,000,000.';
            redirect('/add-money');
        }
        $user = (new User())->findById($userId);
        $amount = round(convertCurrencyAmount($amount, getUserDisplayCurrency($user), getAccountStoredCurrency($account)), 2);
        if (!is_finite($amount) || $amount <= 0) {
            $_SESSION['error'] = 'The amount could not be converted to the account currency. Please try again later.';
            redirect('/add-money');
        }
        $frozen = !empty($account['funds_frozen']) && (empty($account['funds_frozen_until']) || strtotime($account['funds_frozen_until']) > time());
        if ($method === 'bank_transfer' && ($frozen || ($account['status'] ?? '') !== 'active')) {
            $_SESSION['error'] = 'Bank transfer instructions are unavailable while this account’s funds are frozen. Choose an available funding method.';
            redirect('/add-money');
        }
        if ($method !== 'bank_transfer' && !preg_match('/^crypto_[a-z0-9]+$/', $method)) {
            $_SESSION['error'] = 'Select a valid funding method.';
            redirect('/add-money');
        }
        $crypto = $method === 'bank_transfer' ? null : substr($method, 7);
        if ($crypto !== null && !(new CryptoWallet())->getActiveWallet($crypto)) {
            $_SESSION['error'] = 'That crypto wallet is not currently available.';
            redirect('/add-money');
        }
        $fundingModel = new InvestmentFunding();
        $fundingId = $fundingModel->createAccountFunding($userId, $accountId, $amount, $method, null, $crypto ? strtoupper($crypto) : null);
        if (!$fundingId) {
            $_SESSION['error'] = 'Could not create the funding request. Please try again.';
            redirect('/add-money');
        }
        if ($crypto) redirect('/add-money/crypto/' . $fundingId);
        redirect('/add-money/bank/' . $fundingId);
    }

    public function bank($fundingId = null) {
        requireLogin();
        requireNotRestrictedForFinancialActions();
        $funding = (new InvestmentFunding())->findById((int)$fundingId);
        if (!$funding || (int)$funding['user_id'] !== (int)$_SESSION['user_id'] || ($funding['funding_method'] ?? '') !== 'bank_transfer' || empty($funding['destination_account_id'])) {
            $_SESSION['error'] = 'Funding request not found.';
            redirect('/add-money');
        }
        $account = (new Account())->findById((int)$funding['destination_account_id']);
        $user = (new User())->findById((int)$_SESSION['user_id']);
        $frozen = $account && !empty($account['funds_frozen']) && (empty($account['funds_frozen_until']) || strtotime($account['funds_frozen_until']) > time());
        if (!$account || $frozen || ($account['status'] ?? '') !== 'active') {
            $_SESSION['error'] = 'Bank transfer instructions are unavailable for this account.';
            redirect('/add-money');
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCSRFToken($_POST['csrf_token'] ?? '')) {
                $_SESSION['error'] = 'Invalid request. Please try again.';
                redirect('/add-money/bank/' . (int)$fundingId);
            }
            $proof = trim(Security::sanitize($_POST['bank_reference'] ?? ''));
            if ($proof === '') {
                $_SESSION['error'] = 'Enter the bank transfer reference to submit this request.';
                redirect('/add-money/bank/' . (int)$fundingId);
            }
            $fundingModel = new InvestmentFunding();
            if ($fundingModel->submitAccountFundingProof((int)$fundingId, (int)$_SESSION['user_id'], $proof)) {
                $_SESSION['success'] = 'Bank transfer submitted for review. Your account will be credited after verification.';
                redirect('/add-money/bank/' . (int)$fundingId);
            }
            $_SESSION['error'] = 'Could not submit this bank transfer for review.';
            redirect('/add-money/bank/' . (int)$fundingId);
        }
        include __DIR__ . '/../views/account-funding/bank.php';
    }

    public function crypto($fundingId = null) {
        requireLogin();
        requireNotRestrictedForFinancialActions();
        $fundingModel = new InvestmentFunding();
        $funding = $fundingModel->findById((int)$fundingId);
        if (!$funding || (int)$funding['user_id'] !== (int)$_SESSION['user_id'] || strpos((string)$funding['funding_method'], 'crypto_') !== 0 || empty($funding['destination_account_id'])) {
            $_SESSION['error'] = 'Funding request not found.';
            redirect('/add-money');
        }
        $cryptoType = substr($funding['funding_method'], 7);
        $wallet = (new CryptoWallet())->getActiveWallet($cryptoType);
        if (!$wallet) {
            $_SESSION['error'] = 'This crypto wallet is no longer available.';
            redirect('/add-money');
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCSRFToken($_POST['csrf_token'] ?? '')) {
                $_SESSION['error'] = 'Invalid request. Please try again.';
                redirect('/add-money/crypto/' . (int)$fundingId);
            }
            $hash = trim(Security::sanitize($_POST['tx_hash'] ?? ''));
            if ($hash === '' || !$fundingModel->submitAccountFundingProof((int)$fundingId, (int)$_SESSION['user_id'], $hash)) {
                $_SESSION['error'] = 'Enter a transaction hash to submit this payment for review.';
            } else {
                $_SESSION['success'] = 'Crypto payment submitted for review.';
            }
            redirect('/add-money/crypto/' . (int)$fundingId);
        }
        include __DIR__ . '/../views/account-funding/crypto.php';
    }
}
