<?php

$page_title = 'Outstanding Payments';
require_once('includes/load.php');

$type = $_GET['type'] ?? 'customer';

/* ================= SAVE PAYMENT ================= */

if(isset($_POST['save_payment'])){

    $invoice_id = (int)$_POST['invoice_id'];
    $amounts = isset($_POST['amounts']) && is_array($_POST['amounts']) ? $_POST['amounts'] : [];
    $total_amount = 0;
    $remarks = strtoupper(trim($db->escape($_POST['remarks'])));
    $payment_date = $_POST['payment_date'];
    
    $formats = ['d/M/Y', 'd-m-Y', 'Y-m-d'];
    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $payment_date);
        if ($dt instanceof DateTime) {
            $payment_date = $dt->format('Y-m-d');
            break;
        }
    }
    $payment_date = $db->escape($payment_date);

    /* FETCH INVOICE */
    if($type == 'customer'){
        $invoice_query = $db->query("SELECT * FROM invoice WHERE id='" . $invoice_id . "' LIMIT 1");
        $invoice = $db->fetch_array($invoice_query);
    }else{
        $invoice_query = $db->query("SELECT * FROM supplier_ledger WHERE ledger_id='" . $invoice_id . "' LIMIT 1");
        $invoice = $db->fetch_array($invoice_query);
    }

    if(!$invoice){
        $session->msg('d','Record Not Found');
        redirect('payments.php?type='.$type);
    }

    /* VALIDATION */
    foreach($amounts as $amt){
        $total_amount += round((float)$amt, 2);
    }

    if($total_amount <= 0){
        $session->msg('d','Invalid Amount');
        redirect('payments.php?type='.$type);
    }

    /* =========================================================
       🔥🔥 PROFORMA TO TAX INVOICE CONVERSION LOGIC 🔥🔥
       ========================================================= */
    if($type == 'customer' && $invoice['remarks'] == 'PROFORMA'){
        
        // 1. Get next sequence number for regular Tax Invoice
        $fy = find_by_sql("SELECT fy_id, fy_name FROM financial_year_master LIMIT 1");
        $fy_id = isset($fy[0]['fy_id']) ? $fy[0]['fy_id'] : 1;

        $seq = find_by_sql("SELECT * FROM sequence_master WHERE sequence_category='invoice' AND fy_id='$fy_id' LIMIT 1");
        if($seq){
            $next = $seq[0]['last_no'] + 1;
            $db->query("UPDATE sequence_master SET last_no = '$next' WHERE sequence_category = 'invoice' AND fy_id = '$fy_id'");
        }else{
            $next = 1;
            $db->query("INSERT INTO sequence_master (sequence_category, fy_id, last_no) VALUES ('invoice', '$fy_id', 1)");
        }

        $fy_name = substr($fy[0]['fy_name'], 2);
        $final_invoice_no = $fy_name . "/" . $next;

        // 2. INSERT A NEW TAX INVOICE RECORD (Safe Query)
        $esc_terms = $db->escape($invoice['terms_conditions']);
        $quotation_id = !empty($invoice['quotation_id']) ? (int)$invoice['quotation_id'] : "NULL";
        $organization_id = !empty($invoice['organization_id']) ? (int)$invoice['organization_id'] : "NULL";
        $customer_id = (int)$invoice['customer_id'];

        $insert_sql = "INSERT INTO invoice ";
        $insert_sql .= "(invoice_no, invoice_date, customer_id, organization_id, quotation_id, subtotal, gst_total, net_total, paid_amount, due_amount, payment_status, gst_type, remarks, terms_conditions, created_at) ";
        $insert_sql .= "VALUES (";
        $insert_sql .= "'" . $final_invoice_no . "', ";
        $insert_sql .= "'" . $payment_date . "', ";
        $insert_sql .= $customer_id . ", ";
        $insert_sql .= $organization_id . ", ";
        $insert_sql .= $quotation_id . ", ";
        $insert_sql .= "'" . $invoice['subtotal'] . "', ";
        $insert_sql .= "'" . $invoice['gst_total'] . "', ";
        $insert_sql .= "'" . $invoice['net_total'] . "', ";
        $insert_sql .= "0, ";
        $insert_sql .= "'" . $invoice['net_total'] . "', ";
        $insert_sql .= "'Unpaid', ";
        $insert_sql .= "'" . $invoice['gst_type'] . "', ";
        $insert_sql .= "'TAX_INVOICE', ";
        $insert_sql .= "'" . $esc_terms . "', ";
        $insert_sql .= "NOW()";
        $insert_sql .= ")";
        
        $db->query($insert_sql);
        $target_invoice_id = $db->insert_id();

        // 3. Copy items to the new Tax Invoice
        $items = find_by_sql("SELECT * FROM invoice_items WHERE invoice_id = '" . $invoice_id . "'");
        foreach($items as $item){
            $item_sql = "INSERT INTO invoice_items ";
            $item_sql .= "(invoice_id, product_id, qty, rate_excl_gst, discount_amount, gst_percent, rate_incl_gst, cgst_amount, sgst_amount, igst_amount, line_total) ";
            $item_sql .= "VALUES (";
            $item_sql .= "'" . $target_invoice_id . "', ";
            $item_sql .= "'" . $item['product_id'] . "', ";
            $item_sql .= "'" . $item['qty'] . "', ";
            $item_sql .= "'" . $item['rate_excl_gst'] . "', ";
            $item_sql .= "'" . $item['discount_amount'] . "', ";
            $item_sql .= "'" . $item['gst_percent'] . "', ";
            $item_sql .= "'" . $item['rate_incl_gst'] . "', ";
            $item_sql .= "'" . $item['cgst_amount'] . "', ";
            $item_sql .= "'" . $item['sgst_amount'] . "', ";
            $item_sql .= "'" . $item['igst_amount'] . "', ";
            $item_sql .= "'" . $item['line_total'] . "'";
            $item_sql .= ")";
            $db->query($item_sql);
        }

        // 4. Update transaction_master to point to the new Tax Invoice number and change type from 8 to 2
        $db->query("
            UPDATE transaction_master 
            SET bill_indent_no = '" . $final_invoice_no . "', 
                transaction_type = 2, 
                comments = 'TAX_INVOICE' 
            WHERE bill_indent_no = '" . $invoice['invoice_no'] . "'
        ");

        // 5. Shift Old Ledger entries to the New Tax Invoice
        $db->query("UPDATE ledger_entries SET invoice_id = '" . $target_invoice_id . "' WHERE invoice_id = '" . $invoice_id . "'");

        // 6. CLEAR DUE AMOUNT of old Proforma so it hides from Pending list!
        $db->query("UPDATE invoice SET payment_status = 'Converted', remarks = 'PROFORMA (Converted)', due_amount = 0 WHERE id = '" . $invoice_id . "'");

        // 7. SWAP IDs: Ab saari payments nayi Tax Invoice par lagengi!
        $invoice_id = $target_invoice_id;
        $invoice['paid_amount'] = 0; // Naye invoice par pehle se koi payment nahi hai
    }
    /* ========================================================= */


    /* CALCULATE NEW BALANCES FOR THE (NEW OR EXISTING) INVOICE */
    $new_paid = $invoice['paid_amount'] + $total_amount;

    if($type == 'customer'){
        $new_due = round($invoice['net_total'] - $new_paid, 2);
    }else{
        $new_due = round($invoice['bill_amount'] - $new_paid, 2);
    }

    // Round Off Adjustment
    if(abs($new_due) <= 0.21){
        $new_due  = 0;
        if($type == 'customer'){
            $new_paid = $invoice['net_total'];
        } else {
            $new_paid = $invoice['bill_amount'];
        }
    }

    if($new_due <= 0){
        $new_due = 0;
        $status = ($type == 'customer') ? 'Paid' : 1;
    }else{
        $status = ($type == 'customer') ? 'Partial' : 0;
    }

    /* INSERT PAYMENTS */
    foreach($amounts as $mode => $amt){
        $amt = round((float)$amt, 2);
        if($amt <= 0) continue;

        if($type == 'customer'){
            $db->query("
            INSERT INTO payments
            (invoice_id, customer_id, payment_mode, amount, reference_no, payment_date, center_id, created_at)
            VALUES
            ('" . $invoice_id . "', '" . $invoice['customer_id'] . "', '" . $mode . "', '" . $amt . "', '" . $remarks . "', '" . $payment_date . "', '1', NOW())
            ");
        }else{
            $db->query("
            INSERT INTO supplier_payment
            (ledger_id, supplier_id, payment_date, payment_amount, payment_mode, reference_no, created_at, organization_id, center_id)
            VALUES
            ('" . $invoice_id . "', '" . $invoice['supplier_id'] . "', '" . $payment_date . "', '" . $amt . "', '" . $mode . "', '" . $remarks . "', NOW(), '1', '1')
            ");
        }
    }

    /* UPDATE INVOICE */
    if($type == 'customer'){
        $db->query("
        UPDATE invoice
        SET paid_amount='" . $new_paid . "', due_amount='" . $new_due . "', payment_status='" . $status . "'
        WHERE id='" . $invoice_id . "'
        ");
    }else{
        $db->query("
        UPDATE supplier_ledger
        SET paid_amount='" . $new_paid . "', balance_amount='" . $new_due . "', payment_status='" . $status . "'
        WHERE ledger_id='" . $invoice_id . "'
        ");
    }

    /* UPDATE CUSTOMER BALANCE */
    if($type == 'customer'){
        $db->query("
        UPDATE customer_master
        SET balance = balance - " . $total_amount . "
        WHERE id='" . $invoice['customer_id'] . "'
        ");
    }

    /* LEDGER ENTRY */
    if($type == 'customer'){
        $db->query("
        INSERT INTO ledger_entries
        (invoice_id, customer_id, account, type, amount, entry_date)
        VALUES
        ('" . $invoice_id . "', '" . $invoice['customer_id'] . "', 'PAYMENT RECEIVED', 'CREDIT', '" . $total_amount . "', NOW())
        ");
    }

    $session->msg('s','Payment Added Successfully');
    redirect('payments.php?type='.$type);
}

/* ================= FETCH INVOICES ================= */

if($type == 'customer'){

$payments = find_by_sql("

SELECT

i.id,
i.invoice_no,

tm.sale_amount,
tm.sale_gst,
tm.sale_net,

(
SELECT COALESCE(SUM(discount_amount),0)
FROM invoice_items ii
WHERE ii.invoice_id = i.id
) as discount_total,

i.subtotal,
i.gst_total,
i.net_total,
i.paid_amount,
i.due_amount,
i.payment_status,
i.created_at,

c.customer_name as party_name

FROM invoice i

LEFT JOIN customer_master c
ON c.id = i.customer_id

LEFT JOIN transaction_master tm
ON tm.bill_indent_no = i.invoice_no

WHERE i.due_amount > 0

ORDER BY i.id DESC

");

}else{

$payments = find_by_sql("

SELECT

sl.ledger_id as id,

sl.bill_no as invoice_no,

sl.bill_amount as net_total,

sl.paid_amount,

sl.balance_amount as due_amount,

sl.payment_status,

sl.created_at,

sm.supplier_name as party_name

FROM supplier_ledger sl

LEFT JOIN supplier_master sm
ON sm.id = sl.supplier_id

WHERE sl.balance_amount > 0

ORDER BY sl.ledger_id DESC

");

}

/* ================= PAYMENT MODES ================= */

$payment_modes = find_by_sql("

SELECT *

FROM payment_mode_master

WHERE is_active = 1

ORDER BY mode_name ASC

");

include_once('layouts/header.php');
?>

<style>
body{
    background:#f4f7fb;
}

.report-card{
    background:#fff;
    border:none;
    border-radius:16px;
    box-shadow:0 8px 20px rgba(0,0,0,.06);
    margin-bottom:20px;
}

.report-card .panel-heading{
    background:#fff !important;
    border:none !important;
    padding:18px 22px 10px;
}

.report-card .panel-body{
    padding:18px;
}

.table{
    border-collapse:separate;
    border-spacing:0;
}

.table thead th{
    background:#111827 !important;
    color:#fff !important;
    border:none !important;
}

.table-responsive{
    border-radius:12px;
    overflow-x:auto;
    border:1px solid #e5e7eb;
}

.search-box{
    height:40px;
    border-radius:10px;
}

/* Compact Modal Styling */
#paymentModal .modal-dialog {
    width: 100% !important;
    max-width: 580px;
    margin: 30px auto;
}

#paymentModal .modal-content {
    border-radius: 10px;
    border: none;
    box-shadow: 0 10px 25px rgba(0, 0, 0, 0.2);
}

#paymentModal .modal-header {
    background: #111827;
    color: #fff;
    border-top-left-radius: 10px;
    border-top-right-radius: 10px;
    padding: 10px 15px;
}

#paymentModal .modal-header .close {
    color: #fff;
    opacity: 0.8;
}

.payment-modes-wrapper {
    background: #f9fafb;
    border: 1px solid #e5e7eb;
    border-radius: 6px;
    padding: 8px 10px;
}

.payment-mode-item {
    display: flex;
    align-items: center;
    background: #fff;
    padding: 4px 8px;
    border: 1px solid #e5e7eb;
    border-radius: 5px;
    margin-bottom: 6px;
}

.payment-mode-item label {
    margin-bottom: 0;
    cursor: pointer;
    font-weight: 600;
    font-size: 12px;
    color: #374151;
    display: flex;
    align-items: center;
    gap: 6px;
}

/* Green Payment Report Button */
.btn-payment-report {
    background-color: #16a34a;
    color: #ffffff !important;
    font-weight: 600;
    font-size: 13px;
    padding: 6px 14px;
    border-radius: 8px;
    text-decoration: none !important;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    box-shadow: 0 2px 6px rgba(22, 163, 74, 0.2);
    transition: all 0.2s ease;
}

.btn-payment-report:hover {
    background-color: #15803d;
    transform: translateY(-1px);
}

/* ===== RESPONSIVE FIXES FOR MOBILE SCREENS ===== */
@media (max-width: 768px) {
    .report-card .panel-body > div:first-child {
        flex-direction: column !important;
        align-items: stretch !important;
    }
    
    .report-card .panel-body > div:first-child > div {
        width: 100% !important;
        justify-content: space-between !important;
    }

    #paymentModal .modal-dialog {
        margin: 10px;
        width: auto !important;
    }

    #paymentModal .modal-body .row > [class*="col-xs-"] {
        width: 50%;
        margin-bottom: 8px;
    }
    
    #paymentModal .modal-body .row > .col-xs-8,
    #paymentModal .modal-body .row > .col-xs-4 {
        width: 100%;
    }
}
</style>

<div class="row">
<div class="col-md-12">
<div class="report-card">

<div class="panel-heading">
<strong>Outstanding Payments</strong>
</div>

<div class="panel-body">

<?php
$total_due = 0;
foreach($payments as $d){
    $total_due += $d['due_amount'];
}
?>

<!-- FILTER & TOTAL OUTSTANDING ROW -->
<div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">

    <!-- Left Controls: Radio Inputs -->
    <div style="display:flex; align-items:center; gap:20px;">
        <label style="margin:0; font-weight:600; cursor:pointer;">
            <input type="radio" name="outstanding_type" value="customer" <?= ($type=='customer')?'checked':'' ?> onclick="window.location='payments.php?type=customer'">
            Customer Outstanding
        </label>

        <label style="margin:0; font-weight:600; cursor:pointer;">
            <input type="radio" name="outstanding_type" value="supplier" <?= ($type=='supplier')?'checked':'' ?> onclick="window.location='payments.php?type=supplier'">
            Supplier Outstanding
        </label>
    </div>

    <!-- Right Controls: Compact Red Total Outstanding Box & Payment Report Button -->
    <div style="display:flex; align-items:center; gap:12px;">
        
        <!-- SLIM & RED TOTAL OUTSTANDING CARD -->
        <div style="
            background:#fff;
            border:1px solid #fca5a5;
            border-left:4px solid #dc2626;
            border-radius:8px;
            padding:5px 12px;
            display:flex;
            align-items:center;
            gap:10px;
            box-shadow:0 1px 4px rgba(220, 38, 38, 0.08);
        ">
            <span style="font-size:12px; font-weight:600; color:#4b5563;">
                Total Outstanding:
            </span>
            <span style="font-size:16px; font-weight:700; color:#dc2626;">
                ₹ <?= number_format($total_due,2); ?>
            </span>
        </div>

        <!-- GREEN PAYMENT REPORT BUTTON -->
        <a href="payment_report.php?type=<?= $type; ?>&action=generate" class="btn-payment-report">
            <i class="fa fa-file-text-o"></i> Payment Report
        </a>

    </div>

</div>

<input type="text" id="search" class="form-control search-box" placeholder="Search Customer / Invoice">

<br>

<div class="table-responsive">
<table class="table table-bordered table-striped">
<thead>
<tr>
    <th>#</th>
    <th><?= ($type=='customer') ? 'Invoice No' : 'GRN No' ?></th>
    <th><?= ($type=='customer') ? 'Customer' : 'Supplier' ?></th>
    <?php if($type == 'customer'){ ?>
        <th>Amount</th>
        <th>GST</th>
        <th>Paid</th>
        <th>Due</th>
    <?php } else { ?>
        <th>Bill Amount</th>
        <th>Paid</th>
        <th>Due</th>
    <?php } ?>
    <th>Status</th>
    <th>Date</th>
    <th>Action</th>
</tr>
</thead>

<tbody id="paymentTable">

<?php foreach($payments as $i => $p): ?>

<tr>
<td><?= $i+1; ?></td>

<!-- Dynamic Link for Invoice / GRN (Opens in New Tab) -->
<td>
    <?php if($type == 'customer'): ?>
        <!-- Customer Invoice Link -->
        <a href="invoice_print.php?id=<?= $p['id']; ?>" target="_blank" style="color: #2563eb; font-weight: 600; text-decoration: underline;">
            <?= $p['invoice_no']; ?>
        </a>
    <?php else: ?>
        <!-- Supplier GRN Link -->
        <a href="print_grn.php?bill=<?= urlencode($p['invoice_no']); ?>" target="_blank" style="color: #2563eb; font-weight: 600; text-decoration: underline;">
            <?= $p['invoice_no']; ?>
        </a>
    <?php endif; ?>
</td>

<td><?= htmlspecialchars($p['party_name']); ?></td>

<?php if($type == 'customer'){ ?>
    <td>₹ <?= number_format($p['sale_amount'],2); ?></td>
    <td>₹ <?= number_format($p['sale_gst'],2); ?></td>
    <td>₹ <?= number_format($p['paid_amount'],2); ?></td>
    <td><span style="color:red;font-weight:bold;">₹ <?= number_format($p['due_amount'],2); ?></span></td>
<?php } else { ?>
    <td>₹ <?= number_format($p['net_total'],2); ?></td>
    <td>₹ <?= number_format($p['paid_amount'],2); ?></td>
    <td><span style="color:red;font-weight:bold;">₹ <?= number_format($p['due_amount'],2); ?></span></td>
<?php } ?>

<td>
    <?php if($p['payment_status']=="Paid"): ?>
        <span class="label label-success">Paid</span>
    <?php elseif($p['payment_status']=="Partial"): ?>
        <span class="label label-warning">Partial</span>
    <?php else: ?>
        <span class="label label-danger">Unpaid</span>
    <?php endif; ?>
</td>

<td><?= date('d/M/Y', strtotime($p['created_at'])); ?></td>

<td>
    <button class="btn btn-success btn-xs" data-toggle="modal" data-target="#paymentModal" onclick="setPaymentData('<?= $p['id']; ?>','<?= $p['invoice_no']; ?>','<?= addslashes($p['party_name']); ?>','<?= $p['due_amount']; ?>')">
        Add Payment
    </button>
</td>

</tr>

<?php endforeach; ?>

</tbody>
</table>
</div>

</div>
</div>
</div>
</div>

<!-- ================= ADD PAYMENT MODAL ================= -->
<div class="modal fade" id="paymentModal">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h5 class="modal-title" style="margin:0; font-weight:600; font-size:15px;">Add Payment</h5>
      </div>

      <form method="post" action="payments.php?type=<?= htmlspecialchars($type); ?>">
        <div class="modal-body" style="padding: 12px 15px;">
          <input type="hidden" name="invoice_id" id="invoice_id">

          <!-- Top Details Row -->
          <div class="row" style="margin-left:-5px; margin-right:-5px;">
            <div class="col-xs-3" style="padding:0 5px;">
              <label style="font-size:11px; margin-bottom:2px;"><?= ($type=='customer') ? 'Invoice No' : 'GRN No' ?></label>
              <input type="text" id="invoice_no" class="form-control input-sm" style="font-size:12px; height:28px;" readonly>
            </div>

            <div class="col-xs-3" style="padding:0 5px;">
              <label style="font-size:11px; margin-bottom:2px;">Date</label>
              <input type="text" name="payment_date" class="form-control input-sm payment-datepicker" value="<?= date('d/M/Y'); ?>" style="font-size:12px; height:28px;" autocomplete="off" required>
            </div>

            <div class="col-xs-3" style="padding:0 5px;">
              <label style="font-size:11px; margin-bottom:2px;"><?= ($type=='customer') ? 'Customer' : 'Supplier' ?></label>
              <input type="text" id="customer_name" class="form-control input-sm" style="font-size:12px; height:28px;" readonly>
            </div>

            <div class="col-xs-3" style="padding:0 5px;">
              <label style="font-size:11px; margin-bottom:2px;">Due</label>
              <input type="text" id="due_amount" class="form-control input-sm" style="font-size:12px; height:28px; font-weight:bold; color:#dc2626;" readonly>
            </div>
          </div>

          <!-- Payment Modes Section -->
          <div class="form-group" style="margin-top:10px; margin-bottom:10px;">
            <label style="font-size:12px; margin-bottom:4px; font-weight:600;">Payment Mode(s)</label>
            <div class="payment-modes-wrapper">
              <div class="row" style="margin-left:-4px; margin-right:-4px;">
                <?php foreach($payment_modes as $mode): ?>
                <div class="col-xs-6" style="padding:0 4px;">
                  <div class="payment-mode-item">
                    <div style="flex: 1;">
                      <label>
                        <input type="checkbox" class="pay-check" data-target="mode_<?= $mode['id']; ?>" value="<?= htmlspecialchars($mode['mode_name']); ?>">
                        <?= strtoupper($mode['mode_name']); ?>
                      </label>
                    </div>
                    <div style="width: 85px;">
                      <input type="number" step="0.01" min="0" value="" name="amounts[<?= htmlspecialchars($mode['mode_name']); ?>]" id="mode_<?= $mode['id']; ?>" class="form-control input-sm pay-amount-input" style="height:26px; padding:2px 6px; font-size:12px;" placeholder="0.00" disabled>
                    </div>
                  </div>
                </div>
                <?php endforeach; ?>
              </div>
            </div>
          </div>

          <!-- Bottom Remarks & Action Row -->
          <div class="row" style="margin-left:-5px; margin-right:-5px;">
            <div class="col-xs-8" style="padding:0 5px;">
              <input type="text" name="remarks" class="form-control input-sm" style="height:32px; font-size:12px; text-transform: uppercase;" oninput="this.value = this.value.toUpperCase()" placeholder="Remarks / Ref No">
            </div>

            <div class="col-xs-4" style="padding:0 5px;">
              <button type="submit" name="save_payment" class="btn btn-success btn-block btn-sm" style="font-weight:600; height:32px; line-height:1.2;">
                Save Payment
              </button>
            </div>
          </div>

        </div>
      </form>
    </div>
  </div>
</div>

<script>

/* SEARCH */
document.getElementById("search").addEventListener("keyup", function(){
    let value = this.value.toLowerCase();
    document.querySelectorAll("#paymentTable tr").forEach(function(row){
        row.style.display = row.textContent.toLowerCase().includes(value) ? "" : "none";
    });
});

/* SET PAYMENT DATA */
function setPaymentData(id, invoice, customer, due){
    document.getElementById('invoice_id').value = id;
    document.getElementById('invoice_no').value = invoice;
    document.getElementById('customer_name').value = customer;
    document.getElementById('due_amount').value = due;

    // Reset all payment mode checkboxes and inputs when modal opens
    document.querySelectorAll('#paymentModal .pay-check').forEach(function(cb){
        cb.checked = false;
    });
    document.querySelectorAll('#paymentModal .pay-amount-input').forEach(function(inp){
        inp.value = "";
        inp.disabled = true;
    });
}

document.querySelectorAll('#paymentModal .pay-check').forEach(function(check){
    check.addEventListener('change', function(){
        let container = this.closest('.payment-mode-item');
        let target = container.querySelector('.pay-amount-input');
        if(this.checked){
            let due = parseFloat(document.getElementById('due_amount').value) || 0;
            target.disabled = false;
            target.readOnly = false;
            target.value = due.toFixed(2);
            target.focus();
            target.select();
        }else{
            target.disabled = true;
            target.value = "";
        }
    });
});

document.addEventListener("DOMContentLoaded", function () {
    if(typeof flatpickr !== "undefined") {
        flatpickr(".payment-datepicker", {
            dateFormat: "d/M/Y",
            allowInput: false,
            disableMobile: true
        });
    }
});

</script>

<?php include_once('layouts/footer.php'); ?>

<?php if($msg): ?>
<script>
document.addEventListener("DOMContentLoaded", function () {
    <?php foreach($msg as $m): ?>
    Swal.fire({
        icon: "<?= ($m['type']=='s') ? 'success' : 'error'; ?>",
        title: "<?= ($m['type']=='s') ? 'Success' : 'Error'; ?>",
        text: "<?= addslashes($m['text']); ?>",
        confirmButtonColor: "#28a745"
    });
    <?php endforeach; ?>
});
</script>
<?php endif; ?>
