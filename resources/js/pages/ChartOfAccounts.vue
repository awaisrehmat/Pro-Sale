<script setup>
import {computed,onMounted,ref} from 'vue';
import api from '../services/api';
import AppIcon from '../components/common/AppIcon.vue';
import DataPagination from '../components/common/DataPagination.vue';
import {useClientPagination} from '../composables/usePagination';
import {can} from '../services/auth';

const tab=ref('coa'),accounts=ref([]),rules=ref([]),loading=ref(false),saving=ref(false),showForm=ref(false),editing=ref(null),error=ref(''),notice=ref('');
const search=ref(''),classFilter=ref('');
const form=ref({});
const classes=['ASSET','LIABILITY','EQUITY','REVENUE','COGS','EXPENSE'];

function defaults(){
 form.value={parent_id:'',account_code:'',name:'',description:'',account_class:'EXPENSE',normal_balance:'DEBIT',is_postable:true,is_control_account:false,required_subledger_type:'',legacy_account_code:'',is_active:true};
}

const filteredAccounts=computed(()=>accounts.value.filter(a=>{
 if(classFilter.value&&a.account_class!==classFilter.value)return false;
 if(search.value){
  const q=search.value.toLowerCase();
  return a.account_code.toLowerCase().includes(q)||a.name.toLowerCase().includes(q)||(a.system_tag||'').toLowerCase().includes(q)||(a.legacy_account_code||'').toLowerCase().includes(q);
 }
 return true;
}));
const coaPager=useClientPagination(filteredAccounts,25);
const rulesPager=useClientPagination(rules,10);

const parentCandidates=computed(()=>accounts.value.filter(a=>!a.is_postable||a.level<3));
const stats=computed(()=>({
 total:accounts.value.length,
 postable:accounts.value.filter(a=>a.is_postable).length,
 control:accounts.value.filter(a=>a.is_control_account).length,
 rules:rules.value.length,
}));

async function load(){
 loading.value=true;error.value='';
 try{
  const [coaRes,rulesRes]=await Promise.all([api.get('/chart-of-accounts'),api.get('/posting-rules')]);
  accounts.value=coaRes.data.data||[];
  rules.value=rulesRes.data.data||[];
 }catch(e){
  error.value=e.response?.data?.message||'Unable to load Chart of Accounts.';
 }finally{loading.value=false}
}

function create(){editing.value=null;defaults();showForm.value=true;error.value=''}
function edit(acc){
 editing.value=acc.id;
 form.value={
  parent_id:acc.parent_id||'',account_code:acc.account_code,name:acc.name,description:acc.description||'',
  account_class:acc.account_class,normal_balance:acc.normal_balance,is_postable:acc.is_postable,
  is_control_account:acc.is_control_account,required_subledger_type:acc.required_subledger_type||'',
  legacy_account_code:acc.legacy_account_code||'',is_active:acc.is_active,
 };
 showForm.value=true;error.value='';
}

function onParentChange(){
 const parent=accounts.value.find(a=>String(a.id)===String(form.value.parent_id));
 if(parent){form.value.account_class=parent.account_class;form.value.normal_balance=parent.normal_balance}
}

async function save(){
 saving.value=true;error.value='';notice.value='';
 try{
  const payload={...form.value,parent_id:form.value.parent_id||null,required_subledger_type:form.value.required_subledger_type||null,legacy_account_code:form.value.legacy_account_code||null};
  if(editing.value){
   await api.put(`/chart-of-accounts/${editing.value}`,{name:payload.name,description:payload.description,legacy_account_code:payload.legacy_account_code,is_active:payload.is_active});
   notice.value='Account updated successfully.';
  }else{
   await api.post('/chart-of-accounts',payload);
   notice.value='Account created successfully.';
  }
  showForm.value=false;
  await load();
  setTimeout(()=>notice.value='',4000);
 }catch(e){
  error.value=Object.values(e.response?.data?.errors||{}).flat().join(' ')||e.response?.data?.message||'Unable to save account.';
 }finally{saving.value=false}
}

onMounted(()=>{defaults();load()});
</script>

<template>
<div class="page-head">
 <div><span class="eyebrow">Accounting structure</span><h1>Chart of accounts</h1><p class="page-subtitle">Hierarchical 1000–6000 account tree, control accounts, sub-ledger rules, and automated posting templates.</p></div>
 <div class="page-actions"><button v-if="tab==='coa'&&can('gl.manage_coa')" class="with-icon" @click="create"><AppIcon name="plus"/>New account</button></div>
</div>

<div v-if="notice" class="success-message">{{notice}}</div>
<div v-if="error&&!showForm" class="error">{{error}}</div>

<div class="report-summary">
 <div class="summary-card"><span>Total accounts</span><strong>{{stats.total}}</strong></div>
 <div class="summary-card"><span>Postable leaves</span><strong>{{stats.postable}}</strong></div>
 <div class="summary-card"><span>Control accounts</span><strong>{{stats.control}}</strong></div>
 <div class="summary-card"><span>Posting rules</span><strong>{{stats.rules}}</strong></div>
</div>

<div class="report-tabs">
 <button :class="{active:tab==='coa'}" @click="tab='coa'">Chart of accounts</button>
 <button :class="{active:tab==='rules'}" @click="tab='rules'">Posting rules ({{rules.length}})</button>
</div>

<form v-if="showForm&&tab==='coa'" class="panel record-form" @submit.prevent="save">
 <div class="panel-head"><div><h2>{{editing?'Edit account':'Create account'}}</h2><p>{{editing?'Update account label, legacy mapping, or active status.':'Attach a new segmented account under a root class or group.'}}</p></div><button type="button" class="icon-only secondary" @click="showForm=false"><AppIcon name="close"/></button></div>
 <div v-if="error" class="error">{{error}}</div>
 <div class="form-grid">
  <div v-if="!editing" class="field"><label>Parent header / group</label><select v-model="form.parent_id" @change="onParentChange"><option value="">Root class (Level 1)</option><option v-for="p in parentCandidates" :key="p.id" :value="p.id">{{p.account_code}} — {{p.name}}</option></select></div>
  <div v-if="!editing" class="field"><label>Account code</label><input v-model.trim="form.account_code" placeholder="e.g. 6020-02-001" required></div>
  <div class="field"><label>Account name</label><input v-model.trim="form.name" placeholder="e.g. Electricity & Power" required></div>
  <div class="field"><label>Description <span>Optional</span></label><input v-model.trim="form.description" placeholder="Usage notes"></div>
  <div v-if="!editing" class="field"><label>Account class</label><select v-model="form.account_class" :disabled="Boolean(form.parent_id)"><option v-for="c in classes" :key="c" :value="c">{{c}}</option></select></div>
  <div v-if="!editing" class="field"><label>Normal balance</label><select v-model="form.normal_balance"><option value="DEBIT">DEBIT</option><option value="CREDIT">CREDIT</option></select></div>
  <div v-if="!editing" class="field"><label>Required sub-ledger <span>Optional</span></label><select v-model="form.required_subledger_type"><option value="">None</option><option value="VENDOR">VENDOR</option><option value="CUSTOMER">CUSTOMER</option><option value="EMPLOYEE">EMPLOYEE</option><option value="BANK">BANK</option></select></div>
  <div class="field"><label>Legacy code <span>Optional</span></label><input v-model.trim="form.legacy_account_code" placeholder="For v1/legacy migration"></div>
 </div>
 <div class="form-grid" style="margin-top:8px">
  <label v-if="!editing" class="switch-row"><div><strong>Postable leaf account</strong><span>Uncheck for summary header nodes.</span></div><input v-model="form.is_postable" type="checkbox"><i></i></label>
  <label v-if="!editing" class="switch-row"><div><strong>Control account</strong><span>Blocks direct manual journal postings.</span></div><input v-model="form.is_control_account" type="checkbox"><i></i></label>
  <label class="switch-row"><div><strong>Active account</strong><span>Inactive accounts reject new postings.</span></div><input v-model="form.is_active" type="checkbox"><i></i></label>
 </div>
 <div class="form-actions"><button :disabled="saving" class="with-icon"><AppIcon name="save"/>{{saving?'Saving…':editing?'Update account':'Create account'}}</button><button type="button" class="secondary" @click="showForm=false">Cancel</button></div>
</form>

<template v-if="tab==='coa'">
 <section class="panel filter-panel">
  <div class="filter-grid">
   <div class="field" style="grid-column:span 2"><label>Search</label><input v-model="search" placeholder="Code, name, system tag, legacy code…"></div>
   <div class="field"><label>Account class</label><select v-model="classFilter"><option value="">All classes</option><option v-for="c in classes" :key="c" :value="c">{{c}}</option></select></div>
  </div>
 </section>

 <section class="panel list-panel">
  <div v-if="loading" class="table-loading">Loading chart of accounts…</div>
  <div class="table-wrap">
   <table>
    <thead><tr><th>Code</th><th>Account</th><th>Class</th><th>Normal</th><th>Control / Sub-ledger</th><th>System tag</th><th>Status</th><th v-if="can('gl.manage_coa')">Actions</th></tr></thead>
    <tbody>
     <tr v-for="acc in coaPager.pagedItems.value" :key="acc.id" :style="!acc.is_postable?'background:#f9fafb':''">
      <td><strong :style="!acc.is_postable?'color:#175cd3':''">{{acc.account_code}}</strong></td>
      <td><span :style="{paddingLeft:((acc.level-1)*18)+'px',fontWeight:acc.is_postable?'500':'700',color:acc.is_postable?'#344054':'#101828'}">{{acc.name}}</span><small v-if="acc.legacy_account_code" :style="{paddingLeft:((acc.level-1)*18)+'px'}">Legacy: {{acc.legacy_account_code}}</small></td>
      <td><span class="status neutral">{{acc.account_class}}</span></td>
      <td>{{acc.normal_balance}}</td>
      <td><span v-if="acc.is_control_account" class="status warning">Control{{acc.required_subledger_type?' · '+acc.required_subledger_type:''}}</span><span v-else-if="!acc.is_postable" class="status neutral">Header</span><span v-else>Standard</span></td>
      <td><code v-if="acc.system_tag" style="font-size:12px;background:#f2f4f7;padding:2px 6px;border-radius:4px">{{acc.system_tag}}</code><span v-else>—</span></td>
      <td><span class="status" :class="acc.is_active?'success':'neutral'">{{acc.is_active?'Active':'Inactive'}}</span></td>
      <td v-if="can('gl.manage_coa')"><button class="icon-only secondary" title="Edit account" @click="edit(acc)"><AppIcon name="edit"/></button></td>
     </tr>
     <tr v-if="!loading&&!filteredAccounts.length"><td colspan="8"><div class="empty-state">No accounts match your filter.</div></td></tr>
    </tbody>
   </table>
  </div>
  <DataPagination :page="coaPager.page.value" :last-page="coaPager.lastPage.value" :total="coaPager.total.value" :per-page="coaPager.perPage.value" :loading="loading" @page-change="coaPager.setPage" @per-page-change="coaPager.setPerPage" />
 </section>
</template>

<template v-else>
 <div style="display:grid;gap:14px">
  <section v-for="rule in rulesPager.pagedItems.value" :key="rule.id" class="panel list-panel">
   <div class="panel-head" style="padding:14px 16px 10px">
    <div><h2>{{rule.name}} <code style="font-size:12px;color:#175cd3;margin-left:6px">{{rule.rule_code}}</code></h2><p>{{rule.description}} · Event: <strong>{{rule.event_type}}</strong> · v{{rule.version}}</p></div>
    <span class="status" :class="rule.is_active?'success':'neutral'">{{rule.is_active?'Active':'Inactive'}}</span>
   </div>
   <div class="table-wrap">
    <table>
     <thead><tr><th>#</th><th>Type</th><th>Account / System Tag</th><th>Amount key</th><th>Sub-ledger</th><th>Optional</th><th>Memo template</th></tr></thead>
     <tbody>
      <tr v-for="line in rule.lines" :key="line.id">
       <td>{{line.line_order}}</td>
       <td><span class="status" :class="line.entry_type==='D'?'warning':'success'">{{line.entry_type==='D'?'DR':'CR'}}</span></td>
       <td><code style="font-size:12px">{{line.account_system_tag||('Account #'+line.account_id)}}</code></td>
       <td>{{line.amount_key}}</td>
       <td>{{line.subledger_type?`${line.subledger_type} (${line.subledger_key})`:'—'}}</td>
       <td>{{line.is_optional?'Yes':'Required'}}</td>
       <td>{{line.memo_template||'—'}}</td>
      </tr>
     </tbody>
    </table>
   </div>
  </section>
  <DataPagination :page="rulesPager.page.value" :last-page="rulesPager.lastPage.value" :total="rulesPager.total.value" :per-page="rulesPager.perPage.value" @page-change="rulesPager.setPage" @per-page-change="rulesPager.setPerPage" />
 </div>
</template>
</template>
