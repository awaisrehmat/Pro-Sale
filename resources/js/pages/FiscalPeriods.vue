<script setup>
import {onMounted,ref} from 'vue';
import api from '../services/api';
import AppIcon from '../components/common/AppIcon.vue';
import DataPagination from '../components/common/DataPagination.vue';
import {useClientPagination} from '../composables/usePagination';
import {can} from '../services/auth';

const periods=ref([]),pager=useClientPagination(periods,12),loading=ref(false),acting=ref(null),error=ref(''),notice=ref('');
const monthNames=['','Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const fmtDate=v=>v?new Date(v).toLocaleDateString(undefined,{year:'numeric',month:'short',day:'numeric'}):'—';

async function load(){
 loading.value=true;error.value='';
 try{periods.value=(await api.get('/fiscal-periods')).data.data||[]}
 catch(e){error.value=e.response?.data?.message||'Unable to load fiscal periods.'}
 finally{loading.value=false}
}

async function transition(period,action,confirmMsg){
 if(confirmMsg&&!confirm(confirmMsg))return;
 acting.value=period.id;error.value='';notice.value='';
 try{
  const {data}=await api.post(`/fiscal-periods/${period.id}/${action}`);
  notice.value=data.message;
  await load();
  setTimeout(()=>notice.value='',4000);
 }catch(e){
  error.value=e.response?.data?.message||'Unable to update fiscal period status.';
 }finally{acting.value=null}
}

onMounted(load);
</script>

<template>
<div class="page-head">
 <div><span class="eyebrow">Accounting controls</span><h1>Fiscal periods</h1><p class="page-subtitle">Monthly OPEN, SOFT_CLOSED, and permanently LOCKED accounting gates enforced at both service and database trigger levels.</p></div>
</div>

<div v-if="notice" class="success-message">{{notice}}</div>
<div v-if="error" class="error">{{error}}</div>

<section class="panel list-panel">
 <div v-if="loading" class="table-loading">Loading fiscal periods…</div>
 <div class="table-wrap">
  <table>
   <thead><tr><th>Period</th><th>Fiscal year</th><th>Date range</th><th>Status</th><th>Audit trail</th><th v-if="can('fiscal_periods.manage')">Controls</th></tr></thead>
   <tbody>
    <tr v-for="p in pager.pagedItems.value" :key="p.id">
     <td><strong>{{monthNames[p.month]}} {{p.year}}</strong></td>
     <td>{{p.financial_year?.name||'—'}}</td>
     <td>{{fmtDate(p.start_date)}} — {{fmtDate(p.end_date)}}</td>
     <td><span class="status" :class="p.status==='OPEN'?'success':p.status==='SOFT_CLOSED'?'warning':'neutral'">{{p.status}}</span></td>
     <td>
      <small v-if="p.locked_at">Locked {{fmtDate(p.locked_at)}} by {{p.locked_by?.name||'Admin'}}</small>
      <small v-else-if="p.soft_closed_at">Soft-closed {{fmtDate(p.soft_closed_at)}} by {{p.soft_closed_by?.name||'Admin'}}</small>
      <span v-else>—</span>
     </td>
     <td v-if="can('fiscal_periods.manage')">
      <div class="row-actions">
       <button v-if="p.status==='OPEN'" class="secondary" :disabled="acting===p.id" @click="transition(p,'soft-close',`Soft-close ${monthNames[p.month]} ${p.year}? Normal postings will be blocked.`)">Soft close</button>
       <button v-if="p.status==='SOFT_CLOSED'" class="secondary" :disabled="acting===p.id" @click="transition(p,'reopen',`Reopen ${monthNames[p.month]} ${p.year}?`)">Reopen</button>
       <button v-if="p.status!=='LOCKED'" class="secondary danger-button with-icon" :disabled="acting===p.id" @click="transition(p,'lock',`PERMANENTLY LOCK ${monthNames[p.month]} ${p.year}? Locked periods can NEVER be reopened or posted to.`)"><AppIcon name="lock" :size="13"/>Lock</button>
       <span v-else style="font-size:12px;color:#98a2b3">Permanently locked</span>
      </div>
     </td>
    </tr>
    <tr v-if="!loading&&!periods.length"><td colspan="6"><div class="empty-state">No fiscal periods found.</div></td></tr>
   </tbody>
  </table>
 </div>
 <DataPagination :page="pager.page.value" :last-page="pager.lastPage.value" :total="pager.total.value" :per-page="pager.perPage.value" :loading="loading" @page-change="pager.setPage" @per-page-change="pager.setPerPage" />
</section>
</template>
