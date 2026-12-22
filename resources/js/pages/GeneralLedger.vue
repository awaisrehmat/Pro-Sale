<script setup>
import {computed,onMounted,ref,watch} from 'vue';
import api from '../services/api';
import AppIcon from '../components/common/AppIcon.vue';
import {can,companyProfile} from '../services/auth';
import {localDateString,localMonthStartString} from '../services/format';

const tab=ref('journals'),loading=ref(false),error=ref(''),notice=ref('');
const today=localDateString(),monthStart=localMonthStartString();
const currency=computed(()=>String(companyProfile.value?.currency||'PKR').toUpperCase());
const money=minor=>`${currency.value} `+(Number(minor||0)/100).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
const fmtDec=dec=>`${currency.value} `+Number(dec||0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
const fmtDate=v=>v?new Date(v).toLocaleDateString(undefined,{year:'numeric',month:'short',day:'numeric'}):'—';

// Journals Register
const txRows=ref([]),txPage=ref(1),txPagination=ref({current_page:1,last_page:1,total:0,from:0,to:0});
const txFilters=ref({search:'',date_from:'',date_to:'',event_type:''});
const selectedTx=ref(null),reverseReason=ref(''),reversing=ref(false);

// Manual Journal Form
const showManual=ref(false),savingManual=ref(false),accounts=ref([]);
const manualForm=ref({posting_date:today,description:'',idempotency_key:'',allow_soft_closed:false,lines:[]});
const manualAccounts=computed(()=>accounts.value.filter(a=>a.is_postable&&a.is_active&&!a.is_control_account));
const manualDebit=computed(()=>manualForm.value.lines.reduce((s,l)=>s+(l.entry_type==='D'?Math.round(Number(l.amount||0)*100):0),0));
const manualCredit=computed(()=>manualForm.value.lines.reduce((s,l)=>s+(l.entry_type==='C'?Math.round(Number(l.amount||0)*100):0),0));
const manualBalanced=computed(()=>manualDebit.value>0&&manualDebit.value===manualCredit.value&&manualForm.value.lines.length>=2&&manualForm.value.lines.every(l=>l.account_id&&Number(l.amount)>0));

// Statements & Reconciliation
const tb=ref({rows:[],summary:{}}),tbFilters=ref({date_from:'',date_to:''});
const pl=ref({revenue_accounts:[],cogs_accounts:[],expense_accounts:[],summary:{}}),plFilters=ref({date_from:monthStart,date_to:today});
const bs=ref({assets:[],liabilities:[],equity:[],summary:{}}),bsAsOf=ref(today);
const recon=ref(null);
const accountDrill=ref(null),drillLoading=ref(false);

function openManual(){
 manualForm.value={
  posting_date:today,description:'',idempotency_key:`manual:${Date.now()}:${Math.random().toString(36).slice(2,8)}`,allow_soft_closed:false,
  lines:[{account_id:'',entry_type:'D',amount:'',memo:''},{account_id:'',entry_type:'C',amount:'',memo:''}],
 };
 error.value='';showManual.value=true;
}
function addManualLine(type='D'){manualForm.value.lines.push({account_id:'',entry_type:type,amount:'',memo:''})}

async function submitManual(){
 savingManual.value=true;error.value='';notice.value='';
 try{
  const {data}=await api.post('/gl/journals',manualForm.value);
  showManual.value=false;
  notice.value=`Journal ${data.data.journal_number} posted cleanly.`;
  await loadTab();
  setTimeout(()=>notice.value='',4000);
 }catch(e){
  error.value=Object.values(e.response?.data?.errors||{}).flat().join(' ')||e.response?.data?.message||'Unable to post manual journal.';
 }finally{savingManual.value=false}
}

async function openTx(tx){
 error.value='';reverseReason.value='';
 try{selectedTx.value=(await api.get(`/gl/transactions/${tx.id}`)).data.data}
 catch(e){error.value=e.response?.data?.message||'Unable to load transaction.'}
}

async function submitReverse(){
 if(!selectedTx.value||!reverseReason.value.trim())return;
 reversing.value=true;error.value='';
 try{
  const {data}=await api.post(`/gl/transactions/${selectedTx.value.id}/reverse`,{reason:reverseReason.value.trim()});
  notice.value=`Reversal ${data.data.journal_number} posted.`;
  selectedTx.value=null;
  await loadTab();
  setTimeout(()=>notice.value='',4000);
 }catch(e){
  error.value=e.response?.data?.message||'Unable to reverse transaction.';
 }finally{reversing.value=false}
}

async function openAccountLedger(accountId){
 drillLoading.value=true;accountDrill.value={loading:true};
 try{
  accountDrill.value=(await api.get(`/gl/account-ledger/${accountId}`,{params:{date_from:tbFilters.value.date_from||undefined,date_to:tbFilters.value.date_to||undefined}})).data.data;
 }catch(e){
  accountDrill.value=null;error.value=e.response?.data?.message||'Unable to load account ledger.';
 }finally{drillLoading.value=false}
}

async function loadTab(){
 loading.value=true;error.value='';
 try{
  if(tab.value==='journals'){
   const res=(await api.get('/gl/transactions',{params:{...txFilters.value,page:txPage.value}})).data.data;
   txRows.value=res.data||[];
   txPagination.value={current_page:res.current_page,last_page:res.last_page,total:res.total,from:res.from||0,to:res.to||0};
  }else if(tab.value==='trial-balance'){
   tb.value=(await api.get('/gl/trial-balance',{params:tbFilters.value})).data.data;
  }else if(tab.value==='income-statement'){
   pl.value=(await api.get('/gl/income-statement',{params:plFilters.value})).data.data;
  }else if(tab.value==='balance-sheet'){
   bs.value=(await api.get('/gl/balance-sheet',{params:{as_of:bsAsOf.value}})).data.data;
  }else if(tab.value==='reconciliation'){
   recon.value=(await api.get('/gl/reconciliation')).data.data;
  }
 }catch(e){
  error.value=e.response?.data?.message||'Unable to load General Ledger data.';
 }finally{loading.value=false}
}

watch(tab,()=>{txPage.value=1;loadTab()});
onMounted(async()=>{
 try{accounts.value=(await api.get('/chart-of-accounts')).data.data||[]}catch{}
 await loadTab();
});
</script>

<template>
<div class="page-head">
 <div><span class="eyebrow">Financial accounting</span><h1>General ledger</h1><p class="page-subtitle">Auditable journal register, trial balance, financial statements, and live control reconciliation.</p></div>
 <div class="page-actions"><button v-if="can('gl.manual_journal')" class="with-icon" @click="openManual"><AppIcon name="plus"/>Post manual journal</button></div>
</div>

<div v-if="notice" class="success-message">{{notice}}</div>
<div v-if="error&&!showManual&&!selectedTx" class="error">{{error}}</div>

<div class="report-tabs">
 <button :class="{active:tab==='journals'}" @click="tab='journals'">Journal register</button>
 <button :class="{active:tab==='trial-balance'}" @click="tab='trial-balance'">Trial balance</button>
 <button :class="{active:tab==='income-statement'}" @click="tab='income-statement'">Income statement (P&amp;L)</button>
 <button :class="{active:tab==='balance-sheet'}" @click="tab='balance-sheet'">Balance sheet</button>
 <button :class="{active:tab==='reconciliation'}" @click="tab='reconciliation'">Health &amp; reconciliation</button>
</div>

<!-- Manual Journal Form -->
<form v-if="showManual" class="panel record-form" @submit.prevent="submitManual">
 <div class="panel-head"><div><h2>Post manual journal entry</h2><p>Control accounts are protected and cannot receive manual entries. Total Debits must equal Total Credits.</p></div><button type="button" class="icon-only secondary" @click="showManual=false"><AppIcon name="close"/></button></div>
 <div v-if="error" class="error">{{error}}</div>
 <div class="form-grid">
  <div class="field"><label>Posting date</label><input v-model="manualForm.posting_date" type="date" required></div>
  <div class="field" style="grid-column:span 2"><label>Description / narration</label><input v-model.trim="manualForm.description" placeholder="e.g. Monthly depreciation or petty cash adjustment" required></div>
 </div>
 <div class="transaction-table" style="margin-top:12px">
  <table>
   <thead><tr><th>Account (Non-control postable)</th><th style="width:110px">Type</th><th class="number" style="width:160px">Amount ({{currency}})</th><th>Memo</th><th style="width:50px"></th></tr></thead>
   <tbody>
    <tr v-for="(line,i) in manualForm.lines" :key="i">
     <td><select v-model="line.account_id" required><option value="" disabled>Select account…</option><option v-for="a in manualAccounts" :key="a.id" :value="a.id">{{a.account_code}} — {{a.name}}</option></select></td>
     <td><select v-model="line.entry_type"><option value="D">DR (Debit)</option><option value="C">CR (Credit)</option></select></td>
     <td><input v-model="line.amount" type="number" min="0.01" step="0.01" class="number-input" required></td>
     <td><input v-model.trim="line.memo" placeholder="Optional line memo"></td>
     <td><button type="button" class="icon-only secondary danger-button" :disabled="manualForm.lines.length<=2" @click="manualForm.lines.splice(i,1)"><AppIcon name="close"/></button></td>
    </tr>
   </tbody>
  </table>
 </div>
 <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-top:12px">
  <div class="row-actions"><button type="button" class="secondary with-icon" @click="addManualLine('D')"><AppIcon name="plus"/>Add debit line</button><button type="button" class="secondary with-icon" @click="addManualLine('C')"><AppIcon name="plus"/>Add credit line</button></div>
  <div style="display:flex;gap:16px;font-size:12px;align-items:center">
   <span>Debits: <strong>{{money(manualDebit)}}</strong></span>
   <span>Credits: <strong>{{money(manualCredit)}}</strong></span>
   <span class="status" :class="manualBalanced?'success':'warning'">{{manualBalanced?'Zero-sum balanced':'Delta: '+money(manualDebit-manualCredit)}}</span>
  </div>
 </div>
 <div class="form-actions"><button :disabled="!manualBalanced||savingManual" class="with-icon"><AppIcon name="save"/>{{savingManual?'Posting…':'Post balanced journal'}}</button><button type="button" class="secondary" @click="showManual=false">Cancel</button></div>
</form>

<!-- TAB 1: JOURNAL REGISTER -->
<template v-if="tab==='journals'">
 <section class="panel filter-panel">
  <div class="filter-grid">
   <div class="field" style="grid-column:span 2"><label>Search</label><input v-model="txFilters.search" placeholder="Journal #, description, idempotency key…"></div>
   <div class="field"><label>From</label><input v-model="txFilters.date_from" type="date"></div>
   <div class="field"><label>To</label><input v-model="txFilters.date_to" type="date"></div>
   <div class="filter-actions"><button class="with-icon" @click="txPage=1;loadTab()"><AppIcon name="search"/>Filter</button></div>
  </div>
 </section>
 <section class="panel list-panel">
  <div v-if="loading" class="table-loading">Loading journals…</div>
  <div class="table-wrap">
   <table>
    <thead><tr><th>Journal #</th><th>Date</th><th>Event</th><th>Channel</th><th>Description</th><th class="number">Total DR/CR</th><th>Status</th><th>Inspect</th></tr></thead>
    <tbody>
     <tr v-for="tx in txRows" :key="tx.id">
      <td><strong>{{tx.journal_number}}</strong><small>{{tx.idempotency_key}}</small></td>
      <td>{{fmtDate(tx.posting_date)}}</td>
      <td><span class="status neutral">{{tx.event_type}}</span></td>
      <td>{{tx.posting_channel}}</td>
      <td>{{tx.description||'—'}}</td>
      <td class="number"><strong>{{money(tx.total_debit_minor)}}</strong></td>
      <td><span class="status" :class="tx.reversal_of_transaction_id?'warning':tx.is_reversed?'neutral':'success'">{{tx.reversal_of_transaction_id?'Reversal':tx.is_reversed?'Reversed':'Posted'}}</span></td>
      <td><button class="icon-only secondary" title="Inspect lines & audit trail" @click="openTx(tx)"><AppIcon name="eye"/></button></td>
     </tr>
     <tr v-if="!loading&&!txRows.length"><td colspan="8"><div class="empty-state">No GL transactions posted yet.</div></td></tr>
    </tbody>
   </table>
  </div>
  <div v-if="txPagination.last_page>1" class="pagination"><span>Showing {{txPagination.from}}–{{txPagination.to}} of {{txPagination.total}}</span><div><button class="secondary" :disabled="txPage===1" @click="txPage--;loadTab()">Previous</button><span>Page {{txPage}} of {{txPagination.last_page}}</span><button class="secondary" :disabled="txPage===txPagination.last_page" @click="txPage++;loadTab()">Next</button></div></div>
 </section>
</template>

<!-- TAB 2: TRIAL BALANCE -->
<template v-else-if="tab==='trial-balance'">
 <section class="panel filter-panel">
  <div class="filter-grid">
   <div class="field"><label>From</label><input v-model="tbFilters.date_from" type="date"></div>
   <div class="field"><label>To</label><input v-model="tbFilters.date_to" type="date"></div>
   <div class="filter-actions"><button class="with-icon" @click="loadTab"><AppIcon name="search"/>Refresh</button></div>
  </div>
 </section>
 <div class="report-summary">
  <div class="summary-card"><span>Total debits</span><strong>{{fmtDec(tb.summary?.total_debit)}}</strong></div>
  <div class="summary-card"><span>Total credits</span><strong>{{fmtDec(tb.summary?.total_credit)}}</strong></div>
  <div class="summary-card"><span>Zero-sum check</span><strong :style="{color:tb.summary?.is_balanced?'#027a48':'#b42318'}">{{tb.summary?.is_balanced?'Balanced (0.00)':'Unbalanced'}}</strong></div>
 </div>
 <section class="panel list-panel">
  <div v-if="loading" class="table-loading">Calculating trial balance…</div>
  <div class="table-wrap">
   <table>
    <thead><tr><th>Code</th><th>Account</th><th>Class</th><th class="number">Debits</th><th class="number">Credits</th><th class="number">Net balance</th><th>Ledger</th></tr></thead>
    <tbody>
     <tr v-for="r in tb.rows" :key="r.account_id">
      <td><strong>{{r.account_code}}</strong></td>
      <td>{{r.name}}</td>
      <td><span class="status neutral">{{r.account_class}}</span></td>
      <td class="number">{{fmtDec(r.debit)}}</td>
      <td class="number">{{fmtDec(r.credit)}}</td>
      <td class="number"><strong>{{fmtDec(r.net)}}</strong></td>
      <td><button class="icon-only secondary" title="Drill into account ledger" @click="openAccountLedger(r.account_id)"><AppIcon name="eye"/></button></td>
     </tr>
     <tr v-if="!loading&&!tb.rows?.length"><td colspan="7"><div class="empty-state">No posted ledger balances in this range.</div></td></tr>
    </tbody>
   </table>
  </div>
 </section>
</template>

<!-- TAB 3: INCOME STATEMENT -->
<template v-else-if="tab==='income-statement'">
 <section class="panel filter-panel">
  <div class="filter-grid">
   <div class="field"><label>From</label><input v-model="plFilters.date_from" type="date"></div>
   <div class="field"><label>To</label><input v-model="plFilters.date_to" type="date"></div>
   <div class="filter-actions"><button class="with-icon" @click="loadTab"><AppIcon name="search"/>Generate P&amp;L</button></div>
  </div>
 </section>
 <div class="report-summary">
  <div class="summary-card"><span>Net revenue</span><strong>{{fmtDec(pl.summary?.revenue)}}</strong></div>
  <div class="summary-card"><span>Cost of goods sold</span><strong>{{fmtDec(pl.summary?.cogs)}}</strong></div>
  <div class="summary-card"><span>Gross profit</span><strong>{{fmtDec(pl.summary?.gross_profit)}}</strong></div>
  <div class="summary-card"><span>Operating expenses</span><strong>{{fmtDec(pl.summary?.operating_expenses)}}</strong></div>
  <div class="summary-card"><span>Net profit</span><strong :style="{color:(pl.summary?.net_profit_minor||0)>=0?'#027a48':'#b42318'}">{{fmtDec(pl.summary?.net_profit)}}</strong></div>
 </div>
 <section class="panel list-panel">
  <div class="table-wrap">
   <table>
    <thead><tr><th>Section</th><th>Code</th><th>Account</th><th class="number">Debits</th><th class="number">Credits</th><th class="number">Net</th></tr></thead>
    <tbody>
     <tr v-for="r in [...(pl.revenue_accounts||[]),...(pl.cogs_accounts||[]),...(pl.expense_accounts||[])]" :key="r.account_id">
      <td><span class="status neutral">{{r.account_class}}</span></td>
      <td><strong>{{r.account_code}}</strong></td>
      <td>{{r.name}}</td>
      <td class="number">{{fmtDec(r.debit)}}</td>
      <td class="number">{{fmtDec(r.credit)}}</td>
      <td class="number"><strong>{{fmtDec(r.net)}}</strong></td>
     </tr>
     <tr v-if="!loading&&!pl.revenue_accounts?.length&&!pl.cogs_accounts?.length&&!pl.expense_accounts?.length"><td colspan="6"><div class="empty-state">No P&amp;L activity in this period.</div></td></tr>
    </tbody>
   </table>
  </div>
 </section>
</template>

<!-- TAB 4: BALANCE SHEET -->
<template v-else-if="tab==='balance-sheet'">
 <section class="panel filter-panel">
  <div class="filter-grid">
   <div class="field"><label>As of date</label><input v-model="bsAsOf" type="date"></div>
   <div class="filter-actions"><button class="with-icon" @click="loadTab"><AppIcon name="search"/>Generate</button></div>
  </div>
 </section>
 <div class="report-summary">
  <div class="summary-card"><span>Total assets</span><strong>{{fmtDec(bs.summary?.total_assets)}}</strong></div>
  <div class="summary-card"><span>Total liabilities</span><strong>{{fmtDec(bs.summary?.total_liabilities)}}</strong></div>
  <div class="summary-card"><span>Equity + earnings</span><strong>{{fmtDec((Number(bs.summary?.total_equity||0)+Number(bs.summary?.current_earnings||0)).toFixed(2))}}</strong></div>
  <div class="summary-card"><span>Equation (A = L + E)</span><strong :style="{color:bs.summary?.is_balanced?'#027a48':'#b42318'}">{{bs.summary?.is_balanced?'Balanced':'Imbalanced'}}</strong></div>
 </div>
 <div class="financial-detail-grid">
  <section class="panel list-panel"><div class="panel-head" style="padding:14px 16px 8px"><div><h2>Assets</h2></div></div><table><thead><tr><th>Code</th><th>Account</th><th class="number">Balance</th></tr></thead><tbody><tr v-for="r in bs.assets" :key="r.account_id"><td><strong>{{r.account_code}}</strong></td><td>{{r.name}}</td><td class="number"><strong>{{fmtDec(r.net)}}</strong></td></tr><tr v-if="!bs.assets?.length"><td colspan="3" class="empty-state">No asset balances.</td></tr></tbody></table></section>
  <section class="panel list-panel"><div class="panel-head" style="padding:14px 16px 8px"><div><h2>Liabilities &amp; Equity</h2></div></div><table><thead><tr><th>Code</th><th>Account</th><th class="number">Balance</th></tr></thead><tbody><tr v-for="r in [...(bs.liabilities||[]),...(bs.equity||[])]" :key="r.account_id"><td><strong>{{r.account_code}}</strong></td><td>{{r.name}}</td><td class="number"><strong>{{fmtDec(r.net)}}</strong></td></tr><tr><td><strong>—</strong></td><td><em>Current-Period Net Earnings</em></td><td class="number"><strong>{{fmtDec(bs.summary?.current_earnings)}}</strong></td></tr></tbody></table></section>
 </div>
</template>

<!-- TAB 5: HEALTH & RECONCILIATION -->
<template v-else-if="tab==='reconciliation'">
 <div v-if="recon" style="display:grid;gap:14px">
  <section class="panel financial-executive" :style="{borderLeftColor:recon.healthy?'#12b76a':'#f04438'}">
   <span class="eyebrow">Ledger integrity status</span>
   <p><strong>{{recon.healthy?'ALL INVARIANTS HEALTHY':'ANOMALY DETECTED — REVIEW IMMEDIATELY'}}</strong> · Verified across {{recon.hash_chain.transaction_count}} immutable journal transactions.</p>
  </section>
  <div class="report-summary">
   <div class="summary-card"><span>Zero-sum delta</span><strong>{{money(recon.zero_sum.delta_minor)}}</strong></div>
   <div class="summary-card"><span>GRNI clearing delta</span><strong>{{money(recon.grni_reconciliation.delta_minor)}}</strong></div>
   <div class="summary-card"><span>Employee loans delta</span><strong>{{money(recon.employee_loans_reconciliation.delta_minor)}}</strong></div>
   <div class="summary-card"><span>Missing sub-ledgers</span><strong>{{recon.control_subledger_missing_lines}}</strong></div>
   <div class="summary-card"><span>SHA-256 hash chain</span><strong :style="{color:recon.hash_chain.is_valid?'#027a48':'#b42318'}">{{recon.hash_chain.is_valid?'Valid':'Broken'}}</strong></div>
  </div>
 </div>
</template>

<!-- Transaction Detail & Reversal Modal -->
<Teleport to="body">
 <div v-if="selectedTx" class="modal-backdrop" @click.self="selectedTx=null">
  <section class="detail-modal">
   <div class="modal-toolbar"><div><span class="eyebrow">Immutable GL journal</span><strong>{{selectedTx.journal_number}} · {{selectedTx.event_type}}</strong></div><button class="icon-only secondary" @click="selectedTx=null"><AppIcon name="close"/></button></div>
   <div style="padding:20px 24px">
    <div v-if="error" class="error">{{error}}</div>
    <div class="receipt-grid">
     <div><span>Posting date</span><strong>{{fmtDate(selectedTx.posting_date)}}</strong></div>
     <div><span>Channel</span><strong>{{selectedTx.posting_channel}}</strong></div>
     <div><span>Idempotency key</span><strong style="text-transform:none">{{selectedTx.idempotency_key}}</strong></div>
     <div><span>Created by</span><strong>{{selectedTx.creator?.name||'—'}}</strong></div>
    </div>
    <div class="document-table">
     <table>
      <thead><tr><th>#</th><th>Account</th><th>Type</th><th>Sub-ledger</th><th class="number">Debit</th><th class="number">Credit</th><th>Memo</th></tr></thead>
      <tbody>
       <tr v-for="e in selectedTx.entries" :key="e.id">
        <td>{{e.line_no}}</td>
        <td><strong>{{e.account?.account_code}}</strong> {{e.account?.name}}</td>
        <td><span class="status" :class="e.entry_type==='D'?'warning':'success'">{{e.entry_type}}</span></td>
        <td>{{e.subledger_type?`${e.subledger_type} #${e.subledger_id}`:'—'}}</td>
        <td class="number">{{e.debit_minor?money(e.debit_minor):'—'}}</td>
        <td class="number">{{e.credit_minor?money(e.credit_minor):'—'}}</td>
        <td>{{e.memo||'—'}}</td>
       </tr>
      </tbody>
     </table>
    </div>
    <div style="margin-top:14px;padding:12px;background:var(--hr-surface-alt, rgba(115,103,240,0.06));border:1px solid var(--hr-border);border-radius:7px;font-size:12px;color:var(--hr-muted);word-break:break-all">
     <div><strong>SHA-256 Entry Hash:</strong> <code>{{selectedTx.entry_hash}}</code></div>
     <div style="margin-top:4px"><strong>Previous Hash:</strong> <code>{{selectedTx.prev_hash||'GENESIS'}}</code></div>
    </div>
    <form v-if="can('gl.reverse')&&!selectedTx.is_reversed&&!selectedTx.reversal_of_transaction_id" style="margin-top:16px;padding-top:14px;border-top:1px solid var(--hr-border)" @submit.prevent="submitReverse">
     <div class="field"><label>Reverse this transaction (immutable mirror entry)</label><input v-model.trim="reverseReason" placeholder="Mandatory audit reason for reversal…" required></div>
     <div class="form-actions"><button :disabled="reversing" class="danger-button secondary with-icon"><AppIcon name="close"/>{{reversing?'Reversing…':'Post reversal journal'}}</button></div>
    </form>
   </div>
  </section>
 </div>

 <!-- Account Ledger Drilldown Modal -->
 <div v-if="accountDrill" class="modal-backdrop" @click.self="accountDrill=null">
  <section class="detail-modal">
   <div class="modal-toolbar"><div><span class="eyebrow">Account ledger</span><strong>{{accountDrill.account?`${accountDrill.account.account_code} — ${accountDrill.account.name}`:'Loading…'}}</strong></div><button class="icon-only secondary" @click="accountDrill=null"><AppIcon name="close"/></button></div>
   <div style="padding:20px 24px">
    <div v-if="drillLoading" class="empty-state">Loading account ledger…</div>
    <template v-else>
     <div class="report-summary" style="grid-template-columns:repeat(2,1fr)">
      <div class="summary-card"><span>Opening balance</span><strong>{{fmtDec(accountDrill.opening_balance)}}</strong></div>
      <div class="summary-card"><span>Closing balance</span><strong>{{fmtDec(accountDrill.closing_balance)}}</strong></div>
     </div>
     <div class="document-table">
      <table>
       <thead><tr><th>Date</th><th>Journal #</th><th>Sub-ledger</th><th class="number">Debit</th><th class="number">Credit</th><th class="number">Running</th><th>Memo</th></tr></thead>
       <tbody>
        <tr v-for="e in accountDrill.entries" :key="e.id">
         <td>{{fmtDate(e.posting_date)}}</td>
         <td><strong>{{e.journal_number}}</strong></td>
         <td>{{e.subledger_type?`${e.subledger_type} #${e.subledger_id}`:'—'}}</td>
         <td class="number">{{e.debit_minor?fmtDec(e.debit):'—'}}</td>
         <td class="number">{{e.credit_minor?fmtDec(e.credit):'—'}}</td>
         <td class="number"><strong>{{fmtDec(e.running_balance)}}</strong></td>
         <td>{{e.memo||'—'}}</td>
        </tr>
        <tr v-if="!accountDrill.entries?.length"><td colspan="7" class="empty-state">No entries found.</td></tr>
       </tbody>
      </table>
     </div>
    </template>
   </div>
  </section>
 </div>
</Teleport>
</template>
