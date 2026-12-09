<script setup>
import {computed,onMounted,ref,watch} from 'vue';
import api from '../services/api';
import AppIcon from '../components/common/AppIcon.vue';
import {companyProfile} from '../services/auth';
import {localDateString} from '../services/format';

const tab=ref('po'),loading=ref(false),saving=ref(false),error=ref(''),notice=ref('');
const today=localDateString();
const currency=computed(()=>String(companyProfile.value?.currency||'PKR').toUpperCase());
const money=minor=>`${currency.value} `+(Number(minor||0)/100).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
const fmtDate=v=>v?new Date(v).toLocaleDateString(undefined,{year:'numeric',month:'short',day:'numeric'}):'—';

const pos=ref([]),grns=ref([]),invoices=ref([]),suppliers=ref([]),products=ref([]);

// Create PO form
const showPoForm=ref(false);
const poForm=ref({order_date:today,expected_date:'',supplier_id:'',notes:'',items:[]});
function openPoForm(){poForm.value={order_date:today,expected_date:'',supplier_id:'',notes:'',items:[{product_id:'',quantity:1,unit_price:0}]};error.value='';showPoForm.value=true}
function choosePoProduct(item){const p=products.value.find(x=>String(x.id)===String(item.product_id));if(p)item.unit_price=Number(p.purchase_price||0)}

// Create GRN form
const showGrnForm=ref(false);
const grnForm=ref({purchase_order_id:'',received_date:today,notes:'',items:[]});
const receivablePos=computed(()=>pos.value.filter(p=>['APPROVED','PARTIALLY_RECEIVED'].includes(p.status)));
function openGrnForm(po=null){
 grnForm.value={purchase_order_id:po?po.id:'',received_date:today,notes:'',items:[]};
 if(po)populateGrnItems(po);
 error.value='';tab.value='grn';showGrnForm.value=true;
}
function populateGrnItems(po){
 const target=typeof po==='object'?po:pos.value.find(x=>String(x.id)===String(grnForm.value.purchase_order_id));
 if(!target){grnForm.value.items=[];return}
 grnForm.value.items=(target.items||[]).map(i=>{
  const rem=Math.max(0,Number(i.ordered_qty)-Number(i.received_qty));
  return {purchase_order_item_id:i.id,product_name:i.product?.name||`#${i.product_id}`,ordered:i.ordered_qty,remaining:rem,unit_price_minor:i.unit_price_minor,received_qty:rem};
 }).filter(i=>i.remaining>0);
}

// Verify Vendor Invoice form
const showInvForm=ref(false);
const invForm=ref({receiving_order_id:'',supplier_invoice_number:'',invoice_date:today,due_date:'',tax:0,notes:'',items:[]});
const invoiceableGrns=computed(()=>grns.value.filter(g=>g.status==='POSTED'&&(g.items||[]).some(i=>Number(i.received_qty)>Number(i.invoiced_qty))));
function openInvForm(grn=null){
 invForm.value={receiving_order_id:grn?grn.id:'',supplier_invoice_number:'',invoice_date:today,due_date:'',tax:0,notes:'',items:[]};
 if(grn)populateInvItems(grn);
 error.value='';tab.value='invoices';showInvForm.value=true;
}
function populateInvItems(grn){
 const target=typeof grn==='object'?grn:grns.value.find(x=>String(x.id)===String(invForm.value.receiving_order_id));
 if(!target){invForm.value.items=[];return}
 invForm.value.items=(target.items||[]).map(i=>{
  const rem=Math.max(0,Number(i.received_qty)-Number(i.invoiced_qty));
  return {receiving_order_item_id:i.id,product_name:i.product?.name||`#${i.product_id}`,remaining:rem,po_unit_cost_minor:i.po_unit_cost_minor,invoiced_qty:rem,invoice_unit_price:(i.po_unit_cost_minor/100).toFixed(2)};
 }).filter(i=>i.remaining>0);
}
const invPreviewVariance=computed(()=>invForm.value.items.reduce((sum,i)=>{
 const qty=Number(i.invoiced_qty||0);
 const grni=Math.round(qty*i.po_unit_cost_minor);
 const actual=Math.round(qty*Math.round(Number(i.invoice_unit_price||0)*100));
 return sum+(actual-grni);
},0));

// Pay Vendor Invoice modal
const payingInv=ref(null);
const payForm=ref({payment_date:today,amount:'',payment_method:'bank_transfer',reference_number:''});
function openPay(inv){payingInv.value=inv;payForm.value={payment_date:today,amount:(inv.due_minor/100).toFixed(2),payment_method:'bank_transfer',reference_number:''};error.value=''}

async function loadAll(){
 loading.value=true;error.value='';
 try{
  const [poRes,grnRes,invRes]=await Promise.all([api.get('/purchase-orders',{params:{per_page:50}}),api.get('/receiving-orders',{params:{per_page:50}}),api.get('/vendor-invoices',{params:{per_page:50}})]);
  pos.value=poRes.data.data.data||[];
  grns.value=grnRes.data.data.data||[];
  invoices.value=invRes.data.data.data||[];
 }catch(e){error.value=e.response?.data?.message||'Unable to load procurement records.'}
 finally{loading.value=false}
}

async function savePo(){
 saving.value=true;error.value='';notice.value='';
 try{
  const {data}=await api.post('/purchase-orders',poForm.value);
  showPoForm.value=false;notice.value=`PO ${data.data.po_number} created (DRAFT commitment memo).`;
  await loadAll();setTimeout(()=>notice.value='',4000);
 }catch(e){error.value=Object.values(e.response?.data?.errors||{}).flat().join(' ')||e.response?.data?.message||'Unable to create PO.'}
 finally{saving.value=false}
}

async function approvePo(po){
 if(!confirm(`Approve ${po.po_number}? Approved POs remain non-posting commitments until Goods Receipt.`))return;
 error.value='';notice.value='';
 try{
  await api.post(`/purchase-orders/${po.id}/approve`);
  notice.value=`PO ${po.po_number} approved.`;await loadAll();setTimeout(()=>notice.value='',4000);
 }catch(e){error.value=e.response?.data?.message||'Unable to approve PO.'}
}

async function saveGrn(){
 saving.value=true;error.value='';notice.value='';
 try{
  const payload={purchase_order_id:grnForm.value.purchase_order_id,received_date:grnForm.value.received_date,notes:grnForm.value.notes,items:grnForm.value.items.filter(i=>Number(i.received_qty)>0).map(i=>({purchase_order_item_id:i.purchase_order_item_id,received_qty:i.received_qty}))};
  const {data}=await api.post('/receiving-orders',payload);
  showGrnForm.value=false;notice.value=`GRN ${data.data.grn_number} posted (DR Inventory / CR GRNI).`;
  await loadAll();setTimeout(()=>notice.value='',4000);
 }catch(e){error.value=Object.values(e.response?.data?.errors||{}).flat().join(' ')||e.response?.data?.message||'Unable to post GRN.'}
 finally{saving.value=false}
}

async function reverseGrn(grn){
 const reason=prompt(`Reason for reversing ${grn.grn_number}:`);
 if(!reason?.trim())return;
 error.value='';
 try{await api.post(`/receiving-orders/${grn.id}/reverse`,{reason:reason.trim()});notice.value=`${grn.grn_number} reversed.`;await loadAll()}
 catch(e){error.value=e.response?.data?.message||'Unable to reverse GRN.'}
}

async function saveInv(){
 saving.value=true;error.value='';notice.value='';
 try{
  const payload={receiving_order_id:invForm.value.receiving_order_id,supplier_invoice_number:invForm.value.supplier_invoice_number,invoice_date:invForm.value.invoice_date,due_date:invForm.value.due_date||null,tax:invForm.value.tax||0,notes:invForm.value.notes,items:invForm.value.items.filter(i=>Number(i.invoiced_qty)>0).map(i=>({receiving_order_item_id:i.receiving_order_item_id,invoiced_qty:i.invoiced_qty,invoice_unit_price:i.invoice_unit_price}))};
  const {data}=await api.post('/vendor-invoices',payload);
  showInvForm.value=false;notice.value=`Vendor invoice ${data.data.document_number} verified & posted (GRNI cleared, AP credited).`;
  await loadAll();setTimeout(()=>notice.value='',4000);
 }catch(e){error.value=Object.values(e.response?.data?.errors||{}).flat().join(' ')||e.response?.data?.message||'Unable to post vendor invoice.'}
 finally{saving.value=false}
}

async function submitPay(){
 saving.value=true;error.value='';
 try{
  await api.post(`/vendor-invoices/${payingInv.value.id}/pay`,payForm.value);
  notice.value=`Payment posted against ${payingInv.value.document_number}.`;
  payingInv.value=null;await loadAll();setTimeout(()=>notice.value='',4000);
 }catch(e){error.value=Object.values(e.response?.data?.errors||{}).flat().join(' ')||e.response?.data?.message||'Unable to record payment.'}
 finally{saving.value=false}
}

async function reverseInv(inv){
 const reason=prompt(`Reason for reversing ${inv.document_number}:`);
 if(!reason?.trim())return;
 error.value='';
 try{await api.post(`/vendor-invoices/${inv.id}/reverse`,{reason:reason.trim()});notice.value=`${inv.document_number} reversed.`;await loadAll()}
 catch(e){error.value=e.response?.data?.message||'Unable to reverse vendor invoice.'}
}

onMounted(async()=>{
 try{
  const [sRes,pRes]=await Promise.all([api.get('/suppliers',{params:{active:1,per_page:500}}),api.get('/products',{params:{active:1,per_page:500}})]);
  suppliers.value=sRes.data.data.data||[];products.value=pRes.data.data.data||[];
 }catch{}
 await loadAll();
});
</script>

<template>
<div class="page-head">
 <div><span class="eyebrow">ERP v2.0 · 3-Way Match</span><h1>3-Way procurement</h1><p class="page-subtitle">Purchase Order (Memo) → Goods Receipt (DR Inventory / CR GRNI) → Vendor Invoice (DR GRNI ± PPV / CR AP Control).</p></div>
 <div class="page-actions">
  <button v-if="tab==='po'" class="with-icon" @click="openPoForm"><AppIcon name="plus"/>New PO</button>
  <button v-else-if="tab==='grn'" class="with-icon" @click="openGrnForm()"><AppIcon name="plus"/>Post goods receipt</button>
  <button v-else class="with-icon" @click="openInvForm()"><AppIcon name="plus"/>Verify vendor invoice</button>
 </div>
</div>

<div v-if="notice" class="success-message">{{notice}}</div>
<div v-if="error&&!showPoForm&&!showGrnForm&&!showInvForm&&!payingInv" class="error">{{error}}</div>

<div class="report-tabs">
 <button :class="{active:tab==='po'}" @click="tab='po'">1. Purchase orders ({{pos.length}})</button>
 <button :class="{active:tab==='grn'}" @click="tab='grn'">2. Receiving orders / GRN ({{grns.length}})</button>
 <button :class="{active:tab==='invoices'}" @click="tab='invoices'">3. Vendor invoices ({{invoices.length}})</button>
</div>

<!-- PO Form -->
<form v-if="showPoForm&&tab==='po'" class="panel record-form" @submit.prevent="savePo">
 <div class="panel-head"><div><h2>Create purchase order</h2><p>Commitment memo only — zero GL impact until Goods Receipt is posted.</p></div><button type="button" class="icon-only secondary" @click="showPoForm=false"><AppIcon name="close"/></button></div>
 <div v-if="error" class="error">{{error}}</div>
 <div class="form-grid">
  <div class="field"><label>Order date</label><input v-model="poForm.order_date" type="date" required></div>
  <div class="field"><label>Supplier</label><select v-model="poForm.supplier_id" required><option value="" disabled>Select supplier…</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{s.name}}</option></select></div>
  <div class="field"><label>Expected date <span>Optional</span></label><input v-model="poForm.expected_date" type="date"></div>
 </div>
 <div class="transaction-table" style="margin-top:12px">
  <table><thead><tr><th>Product</th><th class="number" style="width:140px">Quantity</th><th class="number" style="width:160px">PO Unit Price</th><th style="width:50px"></th></tr></thead>
   <tbody>
    <tr v-for="(item,i) in poForm.items" :key="i">
     <td><select v-model="item.product_id" required @change="choosePoProduct(item)"><option value="" disabled>Select product…</option><option v-for="p in products" :key="p.id" :value="p.id">{{p.name}} — {{p.sku}}</option></select></td>
     <td><input v-model.number="item.quantity" type="number" min="0.001" step="0.001" class="number-input" required></td>
     <td><input v-model.number="item.unit_price" type="number" min="0" step="0.01" class="number-input" required></td>
     <td><button type="button" class="icon-only secondary danger-button" :disabled="poForm.items.length<=1" @click="poForm.items.splice(i,1)"><AppIcon name="close"/></button></td>
    </tr>
   </tbody>
  </table>
 </div>
 <div class="form-actions"><button type="button" class="secondary with-icon" @click="poForm.items.push({product_id:'',quantity:1,unit_price:0})"><AppIcon name="plus"/>Add item</button><button :disabled="saving" class="with-icon"><AppIcon name="save"/>{{saving?'Saving…':'Create PO'}}</button><button type="button" class="secondary" @click="showPoForm=false">Cancel</button></div>
</form>

<!-- GRN Form -->
<form v-if="showGrnForm&&tab==='grn'" class="panel record-form" @submit.prevent="saveGrn">
 <div class="panel-head"><div><h2>Post goods receipt (GRN)</h2><p>Updates inventory weighted-average cost and posts DR Inventory Asset / CR GRNI Clearing.</p></div><button type="button" class="icon-only secondary" @click="showGrnForm=false"><AppIcon name="close"/></button></div>
 <div v-if="error" class="error">{{error}}</div>
 <div class="form-grid">
  <div class="field"><label>Approved Purchase Order</label><select v-model="grnForm.purchase_order_id" required @change="populateGrnItems"><option value="" disabled>Select approved PO…</option><option v-for="p in receivablePos" :key="p.id" :value="p.id">{{p.po_number}} — {{p.supplier?.name}}</option></select></div>
  <div class="field"><label>Received date</label><input v-model="grnForm.received_date" type="date" required></div>
  <div class="field"><label>Notes <span>Optional</span></label><input v-model.trim="grnForm.notes" placeholder="Delivery challan / warehouse notes"></div>
 </div>
 <div v-if="grnForm.items.length" class="transaction-table" style="margin-top:12px">
  <table><thead><tr><th>Product</th><th class="number">PO Unit Cost</th><th class="number">Remaining</th><th class="number" style="width:160px">Receive Qty</th></tr></thead>
   <tbody>
    <tr v-for="item in grnForm.items" :key="item.purchase_order_item_id">
     <td><strong>{{item.product_name}}</strong></td>
     <td class="number">{{money(item.unit_price_minor)}}</td>
     <td class="number">{{item.remaining}}</td>
     <td><input v-model.number="item.received_qty" type="number" min="0" :max="item.remaining" step="0.001" class="number-input" required></td>
    </tr>
   </tbody>
  </table>
 </div>
 <div class="form-actions"><button :disabled="saving||!grnForm.items.length" class="with-icon"><AppIcon name="save"/>{{saving?'Posting…':'Post GRN to Inventory & GL'}}</button><button type="button" class="secondary" @click="showGrnForm=false">Cancel</button></div>
</form>

<!-- Vendor Invoice Form -->
<form v-if="showInvForm&&tab==='invoices'" class="panel record-form" @submit.prevent="saveInv">
 <div class="panel-head"><div><h2>Verify &amp; post vendor invoice (3-Way Match)</h2><p>Clears GRNI against AP Control and automatically routes price differences to Purchase Price Variance (PPV).</p></div><button type="button" class="icon-only secondary" @click="showInvForm=false"><AppIcon name="close"/></button></div>
 <div v-if="error" class="error">{{error}}</div>
 <div class="form-grid">
  <div class="field"><label>Receiving Order (GRN)</label><select v-model="invForm.receiving_order_id" required @change="populateInvItems"><option value="" disabled>Select posted GRN…</option><option v-for="g in invoiceableGrns" :key="g.id" :value="g.id">{{g.grn_number}} — {{g.supplier?.name}}</option></select></div>
  <div class="field"><label>Supplier invoice #</label><input v-model.trim="invForm.supplier_invoice_number" placeholder="e.g. SUP-9041" required></div>
  <div class="field"><label>Invoice date</label><input v-model="invForm.invoice_date" type="date" required></div>
  <div class="field"><label>Input tax <span>Optional</span></label><input v-model.number="invForm.tax" type="number" min="0" step="0.01"></div>
 </div>
 <div v-if="invForm.items.length" class="transaction-table" style="margin-top:12px">
  <table><thead><tr><th>Product</th><th class="number">PO/GRN Cost</th><th class="number">Uninvoiced</th><th class="number" style="width:140px">Invoice Qty</th><th class="number" style="width:160px">Invoice Unit Price</th></tr></thead>
   <tbody>
    <tr v-for="item in invForm.items" :key="item.receiving_order_item_id">
     <td><strong>{{item.product_name}}</strong></td>
     <td class="number">{{money(item.po_unit_cost_minor)}}</td>
     <td class="number">{{item.remaining}}</td>
     <td><input v-model.number="item.invoiced_qty" type="number" min="0" :max="item.remaining" step="0.001" class="number-input" required></td>
     <td><input v-model="item.invoice_unit_price" type="number" min="0" step="0.01" class="number-input" required></td>
    </tr>
   </tbody>
  </table>
 </div>
 <div v-if="invForm.items.length" style="margin-top:10px;font-size:12px">
  Estimated Purchase Price Variance (PPV): <span class="status" :class="invPreviewVariance===0?'success':invPreviewVariance>0?'warning':'neutral'">{{invPreviewVariance===0?'Exact match (0.00)':(invPreviewVariance>0?'Unfavorable DR ':'Favorable CR ')+money(Math.abs(invPreviewVariance))}}</span>
 </div>
 <div class="form-actions"><button :disabled="saving||!invForm.items.length" class="with-icon"><AppIcon name="save"/>{{saving?'Posting…':'Verify & Post Invoice'}}</button><button type="button" class="secondary" @click="showInvForm=false">Cancel</button></div>
</form>

<!-- TAB 1: PO TABLE -->
<section v-if="tab==='po'" class="panel list-panel">
 <div v-if="loading" class="table-loading">Loading purchase orders…</div>
 <div class="table-wrap"><table><thead><tr><th>PO #</th><th>Date</th><th>Supplier</th><th class="number">Total</th><th>Status</th><th>Actions</th></tr></thead><tbody>
  <tr v-for="po in pos" :key="po.id">
   <td><strong>{{po.po_number}}</strong></td><td>{{fmtDate(po.order_date)}}</td><td>{{po.supplier?.name||'—'}}</td>
   <td class="number"><strong>{{money(po.total_minor)}}</strong></td>
   <td><span class="status" :class="po.status==='RECEIVED'?'success':po.status==='APPROVED'||po.status==='PARTIALLY_RECEIVED'?'warning':'neutral'">{{po.status}}</span></td>
   <td><div class="row-actions"><button v-if="po.status==='DRAFT'" class="secondary" @click="approvePo(po)">Approve</button><button v-if="['APPROVED','PARTIALLY_RECEIVED'].includes(po.status)" class="secondary" @click="openGrnForm(po)">Receive goods</button></div></td>
  </tr>
  <tr v-if="!loading&&!pos.length"><td colspan="6"><div class="empty-state">No purchase orders yet. Create one to start a 3-way match.</div></td></tr>
 </tbody></table></div>
</section>

<!-- TAB 2: GRN TABLE -->
<section v-else-if="tab==='grn'" class="panel list-panel">
 <div v-if="loading" class="table-loading">Loading receiving orders…</div>
 <div class="table-wrap"><table><thead><tr><th>GRN #</th><th>PO #</th><th>Received</th><th>Supplier</th><th class="number">GRNI Cost</th><th>Status</th><th>Actions</th></tr></thead><tbody>
  <tr v-for="g in grns" :key="g.id">
   <td><strong>{{g.grn_number}}</strong></td><td>{{g.purchase_order?.po_number||'—'}}</td><td>{{fmtDate(g.received_date)}}</td><td>{{g.supplier?.name||'—'}}</td>
   <td class="number"><strong>{{money(g.total_cost_minor)}}</strong></td>
   <td><span class="status" :class="g.status==='POSTED'?'success':'neutral'">{{g.status}}</span></td>
   <td><div class="row-actions"><button v-if="g.status==='POSTED'" class="secondary" @click="openInvForm(g)">Verify invoice</button><button v-if="g.status==='POSTED'" class="secondary danger-button" @click="reverseGrn(g)">Reverse</button></div></td>
  </tr>
  <tr v-if="!loading&&!grns.length"><td colspan="7"><div class="empty-state">No goods receipts posted yet.</div></td></tr>
 </tbody></table></div>
</section>

<!-- TAB 3: VENDOR INVOICES TABLE -->
<section v-else class="panel list-panel">
 <div v-if="loading" class="table-loading">Loading vendor invoices…</div>
 <div class="table-wrap"><table><thead><tr><th>Document #</th><th>Supplier Inv #</th><th>GRN #</th><th>Supplier</th><th class="number">GRNI Cleared</th><th class="number">PPV</th><th class="number">Total / Due</th><th>Status</th><th>Actions</th></tr></thead><tbody>
  <tr v-for="inv in invoices" :key="inv.id">
   <td><strong>{{inv.document_number}}</strong><small>{{fmtDate(inv.invoice_date)}}</small></td>
   <td>{{inv.supplier_invoice_number}}</td><td>{{inv.receiving_order?.grn_number||'—'}}</td><td>{{inv.supplier?.name||'—'}}</td>
   <td class="number">{{money(inv.grni_matched_minor)}}</td>
   <td class="number"><span class="status" :class="inv.variance_minor===0?'success':inv.variance_minor>0?'warning':'neutral'">{{money(inv.variance_minor)}}</span></td>
   <td class="number"><strong>{{money(inv.grand_total_minor)}}</strong><small>Due: {{money(inv.due_minor)}}</small></td>
   <td><span class="status" :class="inv.status==='POSTED'?'success':'neutral'">{{inv.status}}</span></td>
   <td><div class="row-actions"><button v-if="inv.status==='POSTED'&&inv.due_minor>0" class="secondary" @click="openPay(inv)">Pay</button><button v-if="inv.status==='POSTED'&&inv.paid_minor===0" class="secondary danger-button" @click="reverseInv(inv)">Reverse</button></div></td>
  </tr>
  <tr v-if="!loading&&!invoices.length"><td colspan="9"><div class="empty-state">No vendor invoices posted yet.</div></td></tr>
 </tbody></table></div>
</section>

<!-- Payment Modal -->
<Teleport to="body">
 <div v-if="payingInv" class="modal-backdrop" @click.self="payingInv=null">
  <section class="detail-modal" style="max-width:480px">
   <div class="modal-toolbar"><div><span class="eyebrow">Vendor payment</span><strong>{{payingInv.document_number}} · Due {{money(payingInv.due_minor)}}</strong></div><button class="icon-only secondary" @click="payingInv=null"><AppIcon name="close"/></button></div>
   <form style="padding:20px" @submit.prevent="submitPay">
    <div v-if="error" class="error">{{error}}</div>
    <div class="field"><label>Payment date</label><input v-model="payForm.payment_date" type="date" required></div>
    <div class="field" style="margin-top:10px"><label>Amount ({{currency}})</label><input v-model="payForm.amount" type="number" min="0.01" :max="(payingInv.due_minor/100).toFixed(2)" step="0.01" required></div>
    <div class="field" style="margin-top:10px"><label>Method</label><select v-model="payForm.payment_method"><option value="bank_transfer">Bank transfer</option><option value="cash">Cash</option><option value="card">Card</option><option value="other">Other</option></select></div>
    <div class="field" style="margin-top:10px"><label>Reference <span>Optional</span></label><input v-model.trim="payForm.reference_number" placeholder="Cheque / wire ref"></div>
    <div class="form-actions"><button :disabled="saving">{{saving?'Posting…':'Post payment (DR AP / CR Bank)'}}</button><button type="button" class="secondary" @click="payingInv=null">Cancel</button></div>
   </form>
  </section>
 </div>
</Teleport>
</template>
