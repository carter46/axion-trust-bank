<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Account.php';
require_once __DIR__ . '/User.php';
require_once __DIR__ . '/Transaction.php';
require_once __DIR__ . '/JointAccount.php';

class InvestmentFunding {
    private $db;
    
    public function __construct() {
        $this->db = Database::getInstance();
    }
    
    // Create funding request
    public function create($data) {
        $sql = "INSERT INTO investment_funding (
                    user_id, amount, funding_method, crypto_currency, 
                    crypto_address, account_id, status, notes
                ) VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)";
        
        $result = $this->db->query($sql, [
            $data['user_id'],
            $data['amount'],
            $data['funding_method'],
            $data['crypto_currency'] ?? null,
            $data['crypto_address'] ?? null,
            $data['account_id'] ?? null,
            $data['notes'] ?? null
        ]);
        
        if ($result) {
            $fundingId = $this->db->getConnection()->lastInsertId();
            
            // If funding from bank balance, process immediately
            if ($data['funding_method'] === 'bank_balance' && !empty($data['account_id'])) {
                return $this->processBankFunding($fundingId);
            }
            
            return ['success' => true, 'funding_id' => $fundingId, 'requires_crypto_payment' => strpos($data['funding_method'], 'crypto_') !== false];
        }
        
        return ['success' => false, 'message' => 'Failed to create funding request'];
    }

    /** Create a pending external deposit request targeting a bank account. */
    public function createAccountFunding($userId, $destinationAccountId, $amount, $method, $notes = null, $cryptoCurrency = null) {
        $stmt = $this->db->query(
            "INSERT INTO investment_funding (user_id, amount, funding_method, crypto_currency, destination_account_id, status, notes)
             VALUES (?, ?, ?, ?, ?, 'pending', ?)",
            [(int)$userId, (float)$amount, $method, $cryptoCurrency, (int)$destinationAccountId, $notes]
        );
        if (!$stmt) return false;
        return (int)$this->db->getConnection()->lastInsertId();
    }

    public function submitAccountFundingProof($fundingId, $userId, $proof) {
        if (trim((string)$proof) === '') return false;
        $this->db->beginTransaction();
        try {
        $lockedStmt = $this->db->query('SELECT * FROM investment_funding WHERE id = ? FOR UPDATE', [(int)$fundingId]);
        $funding = $lockedStmt ? $lockedStmt->fetch() : null;
        if (!$funding || (int)$funding['user_id'] !== (int)$userId || ($funding['status'] ?? '') !== 'pending' || empty($funding['destination_account_id'])) {
            $this->db->rollback();
            return false;
        }
        $isCrypto = strpos((string)$funding['funding_method'], 'crypto_') === 0;
        if (!$isCrypto && ($funding['funding_method'] ?? '') !== 'bank_transfer') {
            $this->db->rollback();
            return false;
        }
        if (($isCrypto && !empty($funding['crypto_tx_hash'])) || (!$isCrypto && strpos((string)($funding['notes'] ?? ''), 'Bank reference:') !== false)) {
            $this->db->rollback();
            return false;
        }
        if ($isCrypto) {
            $proofUpdate = $this->db->query("UPDATE investment_funding SET crypto_tx_hash = ?, notes = CONCAT(COALESCE(notes, ''), '\\nTransaction Hash: ', ?) WHERE id = ? AND status = 'pending' AND (crypto_tx_hash IS NULL OR crypto_tx_hash = '')", [$proof, $proof, $fundingId]);
        } else {
            $proofUpdate = $this->db->query("UPDATE investment_funding SET notes = CONCAT(COALESCE(notes, ''), '\\nBank reference: ', ?) WHERE id = ? AND status = 'pending' AND (notes IS NULL OR notes NOT LIKE '%Bank reference:%')", [$proof, $proof, $fundingId]);
        }
        if ($proofUpdate === false || $proofUpdate->rowCount() !== 1) { $this->db->rollback(); return false; }
        $transaction = new Transaction();
        $createdTransaction = $transaction->create([
            'user_id' => (int)$userId,
            'account_id' => (int)$funding['destination_account_id'],
            'transaction_type' => 'credit',
            'category' => 'account_funding',
            'amount' => (float)$funding['amount'],
            'description' => ucfirst($isCrypto ? 'Crypto' : 'Bank transfer') . ' account funding request #' . (int)$fundingId,
            'status' => 'pending',
        ]);
        if (empty($createdTransaction['success'])) { $this->db->rollback(); return false; }
        if ($this->db->query('UPDATE investment_funding SET transaction_id = ? WHERE id = ?', [(int)$createdTransaction['transaction_id'], (int)$fundingId]) === false) {
            $this->db->rollback();
            return false;
        }
        $this->db->commit();
        return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollback();
            error_log('Account funding proof submission failed: ' . $e->getMessage());
            return false;
        }
    }
    
    // Process bank balance funding (instant)
    private function processBankFunding($fundingId) {
        $this->db->beginTransaction();
        try {
            $fundingStmt = $this->db->query('SELECT * FROM investment_funding WHERE id = ? FOR UPDATE', [(int)$fundingId]);
            $funding = $fundingStmt ? $fundingStmt->fetch() : null;
            if (!$funding || ($funding['status'] ?? '') !== 'pending') throw new RuntimeException('Funding request is not pending');
            $accountStmt = $this->db->query('SELECT * FROM accounts WHERE id = ? FOR UPDATE', [(int)$funding['account_id']]);
            $account = $accountStmt ? $accountStmt->fetch() : null;
            if (!$account || (int)$account['user_id'] !== (int)$funding['user_id'] || ($account['status'] ?? '') !== 'active') throw new RuntimeException('Source account unavailable');
            $frozen = $account && !empty($account['funds_frozen']) && (empty($account['funds_frozen_until']) || strtotime($account['funds_frozen_until']) > time());
            if (!$account || $frozen) throw new RuntimeException($frozen ? 'Funds in the selected account are frozen' : 'Source account not found');
            $availableBefore = isset($account['available_balance']) && $account['available_balance'] !== null ? (float)$account['available_balance'] : (float)$account['balance'];
            if ((float)$account['balance'] < (float)$funding['amount'] || $availableBefore < (float)$funding['amount']) throw new RuntimeException('Insufficient available account balance');

            // Deduct from account
            $nextAccountBalance = (float)$account['balance'] - (float)$funding['amount'];
            $nextAvailableBalance = $availableBefore - (float)$funding['amount'];
            if ($this->db->query('UPDATE accounts SET balance = ?, available_balance = ?, updated_at = NOW() WHERE id = ?', [$nextAccountBalance, $nextAvailableBalance, (int)$funding['account_id']]) === false) {
                throw new RuntimeException('Could not debit source account');
            }
            
            // Credit investment balance
            $userModel = new User();
            $userStmt = $this->db->query('SELECT investment_balance FROM users WHERE id = ? FOR UPDATE', [(int)$funding['user_id']]);
            $user = $userStmt ? $userStmt->fetch() : null;
            if (!$user) throw new RuntimeException('Funding user not found');
            $newBalance = (float)($user['investment_balance'] ?? 0) + (float)$funding['amount'];
            $sql = "UPDATE users SET investment_balance = ? WHERE id = ?";
            if ($this->db->query($sql, [$newBalance, $funding['user_id']]) === false) throw new RuntimeException('Could not update investment balance');
            
            // Update funding status
            if ($this->db->query("UPDATE investment_funding SET status = 'completed', processed_at = NOW(), notes = 'Bank funding completed successfully' WHERE id = ? AND status = 'pending'", [(int)$fundingId]) === false) {
                throw new RuntimeException('Could not complete bank funding request');
            }
            
            // Create transaction record
            $transactionModel = new Transaction();
            $transactionResult = $transactionModel->create([
                'user_id' => $funding['user_id'],
                'account_id' => $funding['account_id'],
                'transaction_type' => 'debit',
                'category' => 'investment_funding',
                'amount' => $funding['amount'],
                'description' => "Investment account funding - #{$fundingId}",
                'status' => 'pending'
            ]);
            if (empty($transactionResult['success'])) throw new RuntimeException('Could not create investment funding transaction');
            if ($this->db->query("UPDATE transactions SET status = 'completed', balance_before = ?, balance_after = ?, completed_at = NOW() WHERE id = ? AND status = 'pending'", [(float)$account['balance'], $nextAccountBalance, (int)$transactionResult['transaction_id']]) === false) {
                throw new RuntimeException('Could not complete investment funding transaction');
            }
            
            $this->db->commit();
            return ['success' => true, 'funding_id' => $fundingId, 'message' => 'Funding completed'];
            
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollback();
            $this->db->query("UPDATE investment_funding SET status = 'failed', processed_at = NOW(), notes = ? WHERE id = ? AND status = 'pending'", [$e->getMessage(), (int)$fundingId]);
            error_log("Investment Funding Error: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Find by ID
    public function findById($id) {
        $sql = "SELECT * FROM investment_funding WHERE id = ?";
        $stmt = $this->db->query($sql, [$id]);
        return $stmt ? $stmt->fetch() : null;
    }
    
    // Update status
    public function updateStatus($id, $status, $processedBy = null, $notes = null) {
        $sql = "UPDATE investment_funding SET 
                status = ?, 
                processed_at = NOW(),
                processed_by = ?,
                notes = ?
                WHERE id = ?";
        return $this->db->query($sql, [$status, $processedBy, $notes, $id]);
    }
    
    // Get user funding history
    public function getUserFunding($userId, $limit = 50) {
        $sql = "SELECT * FROM investment_funding 
                WHERE user_id = ? 
                ORDER BY created_at DESC 
                LIMIT ?";
        $stmt = $this->db->query($sql, [$userId, $limit]);
        return $stmt ? $stmt->fetchAll() : [];
    }
    
    // Get user funding history - filters out pending crypto without hash
    // All crypto funding must have a hash before appearing in user history
    public function getUserFundingWithHashFilter($userId, $limit = 50) {
        $sql = "SELECT * FROM investment_funding 
                WHERE user_id = ?
                AND (
                    -- Bank funding: show all
                    funding_method = 'bank_balance'
                    OR
                    -- Crypto funding: only show if NOT pending OR (pending AND has hash)
                    (
                        (
                            funding_method LIKE 'crypto_%'
                            OR funding_method = 'crypto_other'
                            OR (crypto_currency IS NOT NULL AND crypto_currency != '')
                        )
                        AND (
                            status != 'pending' 
                            OR (
                                crypto_tx_hash IS NOT NULL 
                                AND crypto_tx_hash != '' 
                                AND LENGTH(TRIM(crypto_tx_hash)) > 0
                            )
                        )
                    )
                )
                ORDER BY created_at DESC 
                LIMIT ?";
        $stmt = $this->db->query($sql, [$userId, $limit]);
        return $stmt ? $stmt->fetchAll() : [];
    }
    
    // Get all pending crypto funding (for admin) - only those with transaction hash submitted
    public function getPendingCryptoFunding($limit = 100) {
        $sql = "SELECT inf.*, u.full_name, u.email, u.phone 
                FROM investment_funding inf
                LEFT JOIN users u ON inf.user_id = u.id
                WHERE inf.status = 'pending' 
                AND (
                    (inf.funding_method = 'bank_transfer' AND inf.destination_account_id IS NOT NULL AND inf.notes LIKE '%Bank reference:%')
                    OR
                    inf.funding_method LIKE 'crypto_%' 
                    OR inf.funding_method = 'crypto_other'
                    OR (inf.crypto_currency IS NOT NULL AND inf.crypto_currency != '')
                )
                AND ((inf.funding_method = 'bank_transfer' AND inf.notes LIKE '%Bank reference:%') OR (inf.crypto_tx_hash IS NOT NULL AND inf.crypto_tx_hash != '' AND LENGTH(TRIM(inf.crypto_tx_hash)) > 0))
                ORDER BY inf.created_at DESC 
                LIMIT ?";
        $stmt = $this->db->query($sql, [$limit]);
        $result = $stmt ? $stmt->fetchAll() : [];
        
        // Debug logging
        error_log("InvestmentFunding::getPendingCryptoFunding - Found " . count($result) . " records");
        if (count($result) > 0) {
            error_log("Sample record: " . json_encode($result[0]));
        }
        
        return $result;
    }
    
    // Get ALL crypto funding records (for admin history tab)
    // Shows all crypto funding regardless of status or hash
    public function getAllCryptoFunding($limit = 200) {
        $sql = "SELECT inf.*, u.full_name, u.email, u.phone 
                FROM investment_funding inf
                LEFT JOIN users u ON inf.user_id = u.id
                WHERE (inf.funding_method = 'bank_transfer' AND inf.destination_account_id IS NOT NULL) OR (
                    inf.funding_method LIKE 'crypto_%'
                    OR inf.funding_method = 'crypto_other'
                    OR (inf.crypto_currency IS NOT NULL AND inf.crypto_currency != '')
                )
                ORDER BY inf.created_at DESC 
                LIMIT ?";
        $stmt = $this->db->query($sql, [$limit]);
        $result = $stmt ? $stmt->fetchAll() : [];
        
        // Debug logging
        error_log("InvestmentFunding::getAllCryptoFunding - Found " . count($result) . " records");
        if (count($result) > 0) {
            error_log("Sample record: " . json_encode($result[0]));
        }
        
        return $result;
    }
    
    // Approve crypto funding (credit investment balance)
    public function approveCryptoFunding($fundingId, $processedBy) {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->query('SELECT * FROM investment_funding WHERE id = ? FOR UPDATE', [(int)$fundingId]);
            $funding = $stmt ? $stmt->fetch() : null;
            if (!$funding) throw new RuntimeException('Funding request not found');
            if (($funding['status'] ?? '') !== 'pending') throw new RuntimeException('Funding request is no longer pending');

            $isBankTransfer = ($funding['funding_method'] ?? '') === 'bank_transfer';
            $isCrypto = strpos((string)($funding['funding_method'] ?? ''), 'crypto_') === 0;
            if (!$isBankTransfer && !$isCrypto) throw new RuntimeException('Unsupported external funding method');
            if ($isBankTransfer && (empty($funding['destination_account_id']) || strpos((string)($funding['notes'] ?? ''), 'Bank reference:') === false)) {
                throw new RuntimeException('A submitted bank transfer reference is required before approval');
            }
            if ($isCrypto && empty($funding['crypto_tx_hash'])) throw new RuntimeException('A submitted crypto transaction hash is required before approval');
            if ((float)$funding['amount'] <= 0) throw new RuntimeException('Funding amount is invalid');

            if (!empty($funding['destination_account_id'])) {
                $accountStmt = $this->db->query('SELECT * FROM accounts WHERE id = ? FOR UPDATE', [(int)$funding['destination_account_id']]);
                $account = $accountStmt ? $accountStmt->fetch() : null;
                $hasDestinationAccess = $account && ((int)$account['user_id'] === (int)$funding['user_id'] || (new JointAccount())->userHasAccess((int)$funding['user_id'], (int)$funding['destination_account_id']));
                if (!$hasDestinationAccess || ($account['status'] ?? '') === 'closed' || ($isBankTransfer && ($account['status'] ?? '') !== 'active')) throw new RuntimeException('Destination account unavailable');
                $stillFrozen = !empty($account['funds_frozen']) && (empty($account['funds_frozen_until']) || strtotime($account['funds_frozen_until']) > time());
                if ($isBankTransfer && $stillFrozen) throw new RuntimeException('Bank deposits cannot be approved while the destination account is frozen');

                $transactionStmt = $this->db->query('SELECT id, user_id, account_id, amount, status, category FROM transactions WHERE id = ? FOR UPDATE', [(int)($funding['transaction_id'] ?? 0)]);
                $transaction = $transactionStmt ? $transactionStmt->fetch() : null;
                if (!$transaction || (int)$transaction['user_id'] !== (int)$funding['user_id'] || (int)$transaction['account_id'] !== (int)$funding['destination_account_id'] || abs((float)$transaction['amount'] - (float)$funding['amount']) > 0.001 || ($transaction['category'] ?? '') !== 'account_funding' || ($transaction['status'] ?? '') !== 'pending') {
                    throw new RuntimeException('Pending account funding transaction not found');
                }

                $before = (float)$account['balance'];
                $after = $before + (float)$funding['amount'];
                $availableBefore = isset($account['available_balance']) && $account['available_balance'] !== null ? (float)$account['available_balance'] : $before;
                $availableAfter = $availableBefore + (float)$funding['amount'];
                if ($this->db->query('UPDATE accounts SET balance = ?, available_balance = ?, updated_at = NOW() WHERE id = ?', [$after, $availableAfter, (int)$funding['destination_account_id']]) === false) {
                    throw new RuntimeException('Could not update destination account balance');
                }
                if ($this->db->query("UPDATE transactions SET status = 'completed', balance_before = ?, balance_after = ?, completed_at = NOW() WHERE id = ? AND status = 'pending'", [$before, $after, (int)$funding['transaction_id']]) === false) {
                    throw new RuntimeException('Could not complete funding transaction');
                }
            } else {
                // Legacy investment crypto funding still targets the investment balance.
                $userStmt = $this->db->query('SELECT investment_balance FROM users WHERE id = ? FOR UPDATE', [(int)$funding['user_id']]);
                $user = $userStmt ? $userStmt->fetch() : null;
                if (!$user) throw new RuntimeException('Funding user not found');
                $newBalance = (float)($user['investment_balance'] ?? 0) + (float)$funding['amount'];
                if ($this->db->query('UPDATE users SET investment_balance = ? WHERE id = ?', [$newBalance, (int)$funding['user_id']]) === false) {
                    throw new RuntimeException('Could not update investment balance');
                }
                if (!empty($funding['transaction_id'])) {
                    $this->db->query("UPDATE transactions SET status = 'completed', completed_at = NOW() WHERE id = ? AND status = 'pending'", [(int)$funding['transaction_id']]);
                } else {
                    $this->db->query("UPDATE transactions SET status = 'completed', completed_at = NOW() WHERE transaction_ref = ? AND category = 'investment_funding'", ['CRYPTO-' . $fundingId]);
                }
            }

            $statusUpdate = $this->db->query("UPDATE investment_funding SET status = 'completed', processed_at = NOW(), processed_by = ?, notes = CONCAT(COALESCE(notes, ''), '\\nApproved by admin') WHERE id = ? AND status = 'pending'", [(int)$processedBy, (int)$fundingId]);
            if ($statusUpdate === false) throw new RuntimeException('Could not finalize funding request');
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollback();
            error_log('Approve funding error: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }

        // Notification failure must never make a committed credit look retryable.
        try {
            require_once __DIR__ . '/Notification.php';
            require_once __DIR__ . '/../includes/functions.php';
            (new Notification())->create(
                (int)$funding['user_id'],
                $isBankTransfer ? 'Bank Deposit Approved' : 'Crypto Payment Approved',
                'Your ' . ($isBankTransfer ? 'bank deposit' : 'crypto payment') . ' of ' . formatInvestmentAmountForUser($funding['amount'], ['currency' => DEFAULT_CURRENCY]) . ' has been verified and credited.',
                'success',
                !empty($funding['destination_account_id']) ? '/account' : '/investment'
            );
        } catch (Throwable $e) {
            error_log('Funding approval notification failed: ' . $e->getMessage());
        }
        return ['success' => true, 'message' => 'Funding approved successfully'];
    }
    
    // Reject crypto funding
    public function rejectCryptoFunding($fundingId, $processedBy, $reason) {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->query('SELECT * FROM investment_funding WHERE id = ? FOR UPDATE', [(int)$fundingId]);
            $funding = $stmt ? $stmt->fetch() : null;
            if (!$funding) throw new RuntimeException('Funding request not found');
            if (($funding['status'] ?? '') !== 'pending') throw new RuntimeException('Funding request is no longer pending');
            $result = $this->db->query("UPDATE investment_funding SET status = 'failed', processed_at = NOW(), processed_by = ?, notes = CONCAT(COALESCE(notes, ''), '\\nRejected: ', ?) WHERE id = ? AND status = 'pending'", [(int)$processedBy, trim((string)$reason), (int)$fundingId]);
            if ($result === false) throw new RuntimeException('Could not reject funding request');
            if (!empty($funding['transaction_id'])) {
                $this->db->query("UPDATE transactions SET status = 'failed' WHERE id = ? AND status = 'pending'", [(int)$funding['transaction_id']]);
            } elseif (empty($funding['destination_account_id'])) {
                $this->db->query("UPDATE transactions SET status = 'failed' WHERE transaction_ref = ? AND category = 'investment_funding'", ['CRYPTO-' . $fundingId]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollback();
            error_log('Reject funding error: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }

        try {
            require_once __DIR__ . '/Notification.php';
            require_once __DIR__ . '/../includes/functions.php';
            (new Notification())->create(
                (int)$funding['user_id'],
                ($funding['funding_method'] ?? '') === 'bank_transfer' ? 'Bank Deposit Rejected' : 'Crypto Payment Rejected',
                'Your ' . (($funding['funding_method'] ?? '') === 'bank_transfer' ? 'bank deposit' : 'crypto payment') . ' was rejected. Reason: ' . trim((string)$reason),
                'error',
                !empty($funding['destination_account_id']) ? '/account' : '/investment'
            );
        } catch (Throwable $e) {
            error_log('Funding rejection notification failed: ' . $e->getMessage());
        }
        return ['success' => true, 'message' => 'Funding rejected successfully'];
    }
}

