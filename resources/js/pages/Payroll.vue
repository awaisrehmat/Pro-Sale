<script setup>
import {computed,onMounted,ref} from 'vue';
import api from '../services/api';
import AppIcon from '../components/common/AppIcon.vue';
import {companyProfile} from '../services/auth';
import {localDateString} from '../services/format';

const tab=ref('employees'),loading=ref(false),saving=ref(false),error=ref(''),notice=ref('');
const today=localDateString();
const now=new Date();
const currency=computed(()=>String(companyProfile.value?.currency||'PKR').toUpperCase());
const money=minor=>`${currency.value} `+(Number(minor||0)/100).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
const fmtDate=v=>v?new Date(v).toLocaleDateString(undefined,{year:'numeric',month:'short',day:'numeric'}):'—';

const employees=ref([]),loans=ref([]),runs=ref([]);
const activeEmployees=computed(()=>employees.value.filter(e=>e.is_active));

// Employee Form
const showEmp=ref(false);
const empForm=ref({employee_code:'',name:'',designation:'',email:'',phone:'',base_salary:0,is_active:true});
function openEmp(){empForm.value={employee_code:'',name:'',designation:'',email:'',phone:'',base_salary:0,is_active:true};error.value='';showEmp.value=true}

// Loan Form
const showLoan=ref(false);
const loanForm=ref({employee_id:'',disbursed_date:today,principal:'',installment:'',payment_method:'bank_transfer',notes:''});
function openLoan(){loanForm.value={employee_id:'',disbursed_date:today,principal:'',installment:'',payment_method:'bank_transfer',notes:''};error.value='';showLoan.value=true}

// Payroll Run Form
const showRun=ref(false);
const runForm=ref({period_year:now.getFullYear(),period_month:now.getMonth()+1,posting_date:today,items:[]});
function openRun(){
 runForm.value={
  period_year:now.getFullYear(),period_month:now.getMonth()+1,posting_date:today,
  items:activeEmployees.value.map(e=>({employee_id:e.id,name:e.name,employee_code:e.employee_code,gross_salary:(e.base_salary_minor/100).toFixed(2),deduct_loan:true,included:true})),
 };
 error.value='';showRun.value=true;
}

async function loadAll(){
 loading.value=true;error.value='';
 try{
  const [eRes,lRes,rRes]=await Promise.all([api.get('/employees',{params:{per_page:100}}),api.get('/employee-loans',{params:{per_page:50}}),api.get('/payroll-runs',{params:{per_page:50}})]);
  employees.value=eRes.data.data.data||[];loans.value=lRes.data.data.data||[];runs.value=rRes.data.data.data||[];
 }catch(e){error.value=e.response?.data?.message||'Unable to load HR & Payroll records.'}
 finally{loading.value=false}
}

async function saveEmp(){
 saving.value=true;error.value='';
 try{await api.post('/employees',empForm.value);showEmp.value=false;notice.value='Employee added.';await loadAll();setTimeout(()=>notice.value='',4000)}
 catch(e){error.value=Object.values(e.response?.data?.errors||{}).flat().join(' ')||e.response?.data?.message||'Unable to save employee.'}
 finally{saving.value=false}
}

async function saveLoan(){
 saving.value=true;error.value='';
 try{const {data}=await api.post('/employee-loans',loanForm.value);showLoan.value=false;notice.value=`Loan ${data.data.loan_number} disbursed (DR Employee Loans / CR Bank/Cash).`;await loadAll();setTimeout(()=>notice.value='',4000)}
 catch(e){error.value=Object.values(e.response?.data?.errors||{}).flat().join(' ')||e.response?.data?.message||'Unable to disburse loan.'}
 finally{saving.value=false}
}

async function reverseLoan(loan){
 const reason=prompt(`Reason for reversing ${loan.loan_number}:`);
 if(!reason?.trim())return;
 error.value='';
 try{await api.post(`/employee-loans/${loan.id}/reverse`,{reason:reason.trim()});notice.value=`Loan ${loan.loan_number} reversed.`;await loadAll()}
 catch(e){error.value=e.response?.data?.message||'Unable to reverse loan.'}
}

async function saveRun(){
 saving.value=true;error.value='';
 try{
  const items=runForm.value.items.filter(i=>i.included).map(i=>({employee_id:i.employee_id,gross_salary:i.gross_salary,deduct_loan:i.deduct_loan}));
  const {data}=await api.post('/payroll-runs',{period_year:runForm.value.period_year,period_month:runForm.value.period_month,posting_date:runForm.value.posting_date,items});
  showRun.value=false;notice.value=`Payroll ${data.data.run_number} posted (DR Salaries / CR Loans + CR Net Payable).`;
  await loadAll();setTimeout(()=>notice.value='',4000);
 }catch(e){error.value=Object.values(e.response?.data?.errors||{}).flat().join(' ')||e.response?.data?.message||'Unable to post payroll run.'}
 finally{saving.value=false}
}

async function payRun(run){
 if(!confirm(`Disburse net salaries (${money(run.total_net_payable_minor)}) for ${run.run_number} via bank transfer?`))return;
 error.value='';
 try{await api.post(`/payroll-runs/${run.id}/pay`,{payment_method:'bank_transfer',payment_date:today});notice.value=`Payroll ${run.run_number} disbursed.`;await loadAll()}
 catch(e){error.value=e.response?.data?.message||'Unable to pay payroll run.'}
}

async function reverseRun(run){
 const reason=prompt(`Reason for reversing ${run.run_number}:`);
 if(!reason?.trim())return;
 error.value='';
 try{await api.post(`/payroll-runs/${run.id}/reverse`,{reason:reason.trim()});notice.value=`Payroll ${run.run_number} reversed & loan deductions restored.`;await loadAll()}
 catch(e){error.value=e.response?.data?.message||'Unable to reverse payroll run.'}
}

onMounted(loadAll);
</script>

<template>
<div class="page-head">
 <div><span class="eyebrow">ERP v2.0 · HR &amp; Payroll GL</span><h1>Payroll &amp; employee loans</h1><p class="page-subtitle">Employee advances with 1:1 sub-ledger control and automated payroll installment deductions.</p></div>
 <div class="page-actions">
  <button v-if="tab==='employees'" class="with-icon" @click="openEmp"><AppIcon name="plus"/>Add employee</button>
  <button v-else-if="tab==='loans'" class="with-icon" @click="openLoan"><AppIcon name="plus"/>Disburse loan</button>
  <button v-else class="with-icon" @click="openRun"><AppIcon name="plus"/>Post payroll run</button>
 </div>
</div>

<div v-if="notice" class="success-message">{{notice}}</div>
<div v-if="error&&!showEmp&&!showLoan&&!showRun" class="error">{{error}}</div>

<div class="report-tabs">
 <button :class="{active:tab==='employees'}" @click="tab='employees'">Employees ({{employees.length}})</button>
 <button :class="{active:tab==='loans'}" @click="tab='loans'">Employee loans ({{loans.length}})</button>
 <button :class="{active:tab==='runs'}" @click="tab='runs'">Payroll runs ({{runs.length}})</button>
</div>

<!-- Employee Form -->
<form v-if="showEmp&&tab==='employees'" class="panel record-form" @submit.prevent="saveEmp">
 <div class="panel-head"><div><h2>Add employee</h2></div><button type="button" class="icon-only secondary" @click="showEmp=false"><AppIcon name="close"/></button></div>
 <div v-if="error" class="error">{{error}}</div>
 <div class="form-grid">
  <div class="field"><label>Employee code</label><input v-model.trim="empForm.employee_code" placeholder="EMP-001" required></div>
  <div class="field"><label>Full name</label><input v-model.trim="empForm.name" required></div>
  <div class="field"><label>Designation <span>Optional</span></label><input v-model.trim="empForm.designation"></div>
  <div class="field"><label>Base monthly salary ({{currency}})</label><input v-model.number="empForm.base_salary" type="number" min="0" step="0.01" required></div>
  <div class="field"><label>Email <span>Optional</span></label><input v-model.trim="empForm.email" type="email"></div>
  <div class="field"><label>Phone <span>Optional</span></label><input v-model.trim="empForm.phone"></div>
 </div>
 <div class="form-actions"><button :disabled="saving">Save employee</button><button type="button" class="secondary" @click="showEmp=false">Cancel</button></div>
</form>

<!-- Loan Form -->
<form v-if="showLoan&&tab==='loans'" class="panel record-form" @submit.prevent="saveLoan">
 <div class="panel-head"><div><h2>Disburse employee loan / advance</h2><p>Posts DR Employee Loans Receivable (EMPLOYEE) / CR Bank or Cash.</p></div><button type="button" class="icon-only secondary" @click="showLoan=false"><AppIcon name="close"/></button></div>
 <div v-if="error" class="error">{{error}}</div>
 <div class="form-grid">
  <div class="field"><label>Employee</label><select v-model="loanForm.employee_id" required><option value="" disabled>Select employee…</option><option v-for="e in activeEmployees" :key="e.id" :value="e.id">{{e.employee_code}} — {{e.name}}</option></select></div>
  <div class="field"><label>Disbursed date</label><input v-model="loanForm.disbursed_date" type="date" required></div>
  <div class="field"><label>Payment method</label><select v-model="loanForm.payment_method"><option value="bank_transfer">Bank transfer</option><option value="cash">Cash</option></select></div>
  <div class="field"><label>Principal ({{currency}})</label><input v-model="loanForm.principal" type="number" min="0.01" step="0.01" required></div>
  <div class="field"><label>Monthly installment ({{currency}})</label><input v-model="loanForm.installment" type="number" min="0.01" step="0.01" required></div>
  <div class="field"><label>Notes <span>Optional</span></label><input v-model.trim="loanForm.notes"></div>
 </div>
 <div class="form-actions"><button :disabled="saving">Disburse &amp; Post to GL</button><button type="button" class="secondary" @click="showLoan=false">Cancel</button></div>
</form>

<!-- Payroll Run Form -->
<form v-if="showRun&&tab==='runs'" class="panel record-form" @submit.prevent="saveRun">
 <div class="panel-head"><div><h2>Post monthly payroll run</h2><p>Automatically deducts active employee loan installments and reconciles EMPLOYEE control accounts.</p></div><button type="button" class="icon-only secondary" @click="showRun=false"><AppIcon name="close"/></button></div>
 <div v-if="error" class="error">{{error}}</div>
 <div class="form-grid">
  <div class="field"><label>Period year</label><input v-model.number="runForm.period_year" type="number" min="2000" max="2100" required></div>
  <div class="field"><label>Period month (1–12)</label><input v-model.number="runForm.period_month" type="number" min="1" max="12" required></div>
  <div class="field"><label>Posting date</label><input v-model="runForm.posting_date" type="date" required></div>
 </div>
 <div v-if="runForm.items.length" class="transaction-table" style="margin-top:12px">
  <table><thead><tr><th style="width:50px">Include</th><th>Employee</th><th class="number" style="width:180px">Gross Salary ({{currency}})</th><th>Auto-deduct loan</th></tr></thead><tbody>
   <tr v-for="i in runForm.items" :key="i.employee_id">
    <td><input v-model="i.included" type="checkbox" style="width:auto"></td>
    <td><strong>{{i.name}}</strong><small>{{i.employee_code}}</small></td>
    <td><input v-model="i.gross_salary" type="number" min="0.01" step="0.01" class="number-input" :disabled="!i.included"></td>
    <td><input v-model="i.deduct_loan" type="checkbox" style="width:auto" :disabled="!i.included"></td>
   </tr>
  </tbody></table>
 </div>
 <div class="form-actions"><button :disabled="saving||!runForm.items.some(i=>i.included)">Post Payroll to GL</button><button type="button" class="secondary" @click="showRun=false">Cancel</button></div>
</form>

<!-- TAB 1: EMPLOYEES -->
<section v-if="tab==='employees'" class="panel list-panel">
 <div v-if="loading" class="table-loading">Loading employees…</div>
 <div class="table-wrap"><table><thead><tr><th>Code</th><th>Name</th><th>Designation</th><th>Contact</th><th class="number">Base Salary</th><th>Status</th></tr></thead><tbody>
  <tr v-for="e in employees" :key="e.id">
   <td><strong>{{e.employee_code}}</strong></td><td>{{e.name}}</td><td>{{e.designation||'—'}}</td>
   <td>{{e.email||e.phone||'—'}}</td><td class="number"><strong>{{money(e.base_salary_minor)}}</strong></td>
   <td><span class="status" :class="e.is_active?'success':'neutral'">{{e.is_active?'Active':'Inactive'}}</span></td>
  </tr>
  <tr v-if="!loading&&!employees.length"><td colspan="6"><div class="empty-state">No employees added yet.</div></td></tr>
 </tbody></table></div>
</section>

<!-- TAB 2: LOANS -->
<section v-else-if="tab==='loans'" class="panel list-panel">
 <div v-if="loading" class="table-loading">Loading employee loans…</div>
 <div class="table-wrap"><table><thead><tr><th>Loan #</th><th>Employee</th><th>Disbursed</th><th class="number">Principal</th><th class="number">Installment</th><th class="number">Remaining</th><th>Status</th><th>Action</th></tr></thead><tbody>
  <tr v-for="l in loans" :key="l.id">
   <td><strong>{{l.loan_number}}</strong></td><td>{{l.employee?.name||'—'}}</td><td>{{fmtDate(l.disbursed_date)}}</td>
   <td class="number">{{money(l.principal_minor)}}</td><td class="number">{{money(l.installment_minor)}}</td>
   <td class="number"><strong>{{money(l.remaining_minor)}}</strong></td>
   <td><span class="status" :class="l.status==='SETTLED'?'success':l.status==='ACTIVE'?'warning':'neutral'">{{l.status}}</span></td>
   <td><button v-if="l.status==='ACTIVE'&&l.remaining_minor===l.principal_minor" class="secondary danger-button" @click="reverseLoan(l)">Reverse</button></td>
  </tr>
  <tr v-if="!loading&&!loans.length"><td colspan="8"><div class="empty-state">No employee loans recorded yet.</div></td></tr>
 </tbody></table></div>
</section>

<!-- TAB 3: PAYROLL RUNS -->
<section v-else class="panel list-panel">
 <div v-if="loading" class="table-loading">Loading payroll runs…</div>
 <div class="table-wrap"><table><thead><tr><th>Run #</th><th>Period</th><th>Posting Date</th><th class="number">Gross</th><th class="number">Loan Deducted</th><th class="number">Net Payable</th><th>Status</th><th>Actions</th></tr></thead><tbody>
  <tr v-for="r in runs" :key="r.id">
   <td><strong>{{r.run_number}}</strong></td><td>{{r.period_year}}-{{String(r.period_month).padStart(2,'0')}}</td><td>{{fmtDate(r.posting_date)}}</td>
   <td class="number">{{money(r.total_gross_minor)}}</td><td class="number">{{money(r.total_loan_deduction_minor)}}</td>
   <td class="number"><strong>{{money(r.total_net_payable_minor)}}</strong></td>
   <td><span class="status" :class="r.status==='PAID'?'success':r.status==='POSTED'?'warning':'neutral'">{{r.status}}</span></td>
   <td><div class="row-actions"><button v-if="r.status==='POSTED'" class="secondary" @click="payRun(r)">Disburse payout</button><button v-if="r.status==='POSTED'" class="secondary danger-button" @click="reverseRun(r)">Reverse</button></div></td>
  </tr>
  <tr v-if="!loading&&!runs.length"><td colspan="8"><div class="empty-state">No payroll runs posted yet.</div></td></tr>
 </tbody></table></div>
</section>
</template>
