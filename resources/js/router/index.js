import {createRouter,createWebHistory} from 'vue-router';
import Login from '../pages/Login.vue';import Dashboard from '../pages/Dashboard.vue';import ListPage from '../pages/ListPage.vue';import TransactionForm from '../pages/TransactionForm.vue';import Reports from '../pages/Reports.vue';import UserAdministration from '../pages/UserAdministration.vue';import CompanySettings from '../pages/CompanySettings.vue';import ProductCategories from '../pages/ProductCategories.vue';import {can} from '../services/auth';
import {networkState} from '../services/ux';
import Companies from '../pages/Companies.vue';
import Expenses from '../pages/Expenses.vue';
import FinancialYears from '../pages/FinancialYears.vue';
import ChartOfAccounts from '../pages/ChartOfAccounts.vue';
import GeneralLedger from '../pages/GeneralLedger.vue';
import FiscalPeriods from '../pages/FiscalPeriods.vue';
import AccountingDashboard from '../pages/accounting/AccountingDashboard.vue';
import FinancialStatements from '../pages/accounting/FinancialStatements.vue';
import SubledgersControl from '../pages/accounting/SubledgersControl.vue';
import BankReconciliation from '../pages/accounting/BankReconciliation.vue';
import FixedAssets from '../pages/accounting/FixedAssets.vue';
import Projects from '../pages/accounting/Projects.vue';
import ActivityLogs from '../pages/admin/ActivityLogs.vue';
import Procurement from '../pages/Procurement.vue';
import ProcurementDashboard from '../pages/procurement/ProcurementDashboard.vue';
import ProcurementRequisitions from '../pages/procurement/ProcurementRequisitions.vue';
import ProcurementQuotations from '../pages/procurement/ProcurementQuotations.vue';
import ProcurementReturns from '../pages/procurement/ProcurementReturns.vue';
import ProcurementIssuances from '../pages/procurement/ProcurementIssuances.vue';
import ProcurementReports from '../pages/procurement/ProcurementReports.vue';
import SalesDashboard from '../pages/sales/SalesDashboard.vue';
import SalesQuotations from '../pages/sales/SalesQuotations.vue';
import SalesOrders from '../pages/sales/SalesOrders.vue';
import SalesReturns from '../pages/sales/SalesReturns.vue';
import SalesReports from '../pages/sales/SalesReports.vue';
import Payroll from '../pages/Payroll.vue';
import PayrollDashboard from '../pages/payroll/PayrollDashboard.vue';
import PayrollSalaries from '../pages/payroll/PayrollSalaries.vue';
import PayrollSessions from '../pages/payroll/PayrollSessions.vue';
import HrDashboard from '../pages/hr/HrDashboard.vue';
import HrEmployees from '../pages/hr/HrEmployees.vue';
import HrEmployeeProfile from '../pages/hr/HrEmployeeProfile.vue';
import HrSettings from '../pages/hr/HrSettings.vue';
import HrOrgChart from '../pages/hr/HrOrgChart.vue';
import HrAttendance from '../pages/hr/HrAttendance.vue';
import HrRosters from '../pages/hr/HrRosters.vue';
import HrLeaves from '../pages/hr/HrLeaves.vue';
import HrWarnings from '../pages/hr/HrWarnings.vue';
import HrEvaluations from '../pages/hr/HrEvaluations.vue';
import HrFinalSettlements from '../pages/hr/HrFinalSettlements.vue';
import HrReports from '../pages/hr/HrReports.vue';
import HrFuel from '../pages/hr/HrFuel.vue';
import HrRecruitment from '../pages/hr/HrRecruitment.vue';
import HrSelfService from '../pages/hr/HrSelfService.vue';
const resources={products:'products.view',suppliers:'suppliers.view',customers:'customers.view',purchases:'purchases.view',sales:'sales.view','stock-movements':'stock.view'};
const routes=[
 {path:'/login',component:Login},
 {path:'/',component:Dashboard,meta:{auth:true,permission:'dashboard.view'}},
 ...Object.entries(resources).map(([resource,permission])=>({path:`/${resource}`,component:ListPage,props:{resource},meta:{auth:true,permission}})),
 {path:'/payment-vouchers',component:ListPage,props:{resource:'payments',paymentType:'supplier_payment'},meta:{auth:true,permission:'payments.view'}},
 {path:'/receipt-vouchers',component:ListPage,props:{resource:'payments',paymentType:'customer_payment'},meta:{auth:true,permission:'payments.view'}},
 {path:'/expenses',component:Expenses,meta:{auth:true,permission:'expenses.view'}},
 {path:'/fiscal-years',component:FinancialYears,meta:{auth:true,permission:'financial_years.manage'}},
 {path:'/financial-years',redirect:'/fiscal-years'},
 {path:'/chart-of-accounts',component:ChartOfAccounts,meta:{auth:true,permission:'gl.view'}},
 {path:'/general-ledger',component:GeneralLedger,meta:{auth:true,permission:'gl.view'}},
 {path:'/accounting/dashboard',component:AccountingDashboard,meta:{auth:true,permission:'gl.view'}},
 {path:'/accounting/statements',component:FinancialStatements,meta:{auth:true,permission:'gl.view'}},
 {path:'/accounting/subledgers',component:SubledgersControl,meta:{auth:true,permission:'gl.view'}},
 {path:'/accounting/bank-reconciliation',component:BankReconciliation,meta:{auth:true,permission:'gl.view'}},
 {path:'/accounting/fixed-assets',component:FixedAssets,meta:{auth:true,permission:'gl.view'}},
 {path:'/accounting/projects',component:Projects,meta:{auth:true,permission:'gl.view'}},
 {path:'/admin/activity-logs',component:ActivityLogs,meta:{auth:true,permission:'users.manage'}},
 {path:'/fiscal-periods',component:FiscalPeriods,meta:{auth:true,permission:'fiscal_periods.manage'}},
 {path:'/procurement/dashboard',component:ProcurementDashboard,meta:{auth:true,permission:'procurement.manage'}},
 {path:'/procurement/requisitions',component:ProcurementRequisitions,meta:{auth:true,permission:'procurement.manage'}},
 {path:'/procurement/quotations',component:ProcurementQuotations,meta:{auth:true,permission:'procurement.manage'}},
 {path:'/procurement/returns',component:ProcurementReturns,meta:{auth:true,permission:'procurement.manage'}},
 {path:'/procurement/issuances',component:ProcurementIssuances,meta:{auth:true,permission:'procurement.manage'}},
 {path:'/procurement/reports',component:ProcurementReports,meta:{auth:true,permission:'procurement.manage'}},
 {path:'/procurement',component:Procurement,meta:{auth:true,permission:'procurement.manage'}},
 {path:'/sales/dashboard',component:SalesDashboard,meta:{auth:true,permission:'sales.view'}},
 {path:'/sales/quotations',component:SalesQuotations,meta:{auth:true,permission:'sales.view'}},
 {path:'/sales/orders',component:SalesOrders,meta:{auth:true,permission:'sales.view'}},
 {path:'/sales/returns',component:SalesReturns,meta:{auth:true,permission:'sales.view'}},
 {path:'/sales/reports',component:SalesReports,meta:{auth:true,permission:'sales.view'}},
 {path:'/payroll/dashboard',component:PayrollDashboard,meta:{auth:true,permission:'payroll.manage'}},
 {path:'/payroll/sessions',component:PayrollSessions,meta:{auth:true,permission:'payroll.manage'}},
 {path:'/payroll/salaries',component:PayrollSalaries,meta:{auth:true,permission:'payroll.manage'}},
 {path:'/payroll',component:Payroll,meta:{auth:true,permission:'payroll.manage'}},
 {path:'/hr',component:HrDashboard,meta:{auth:true,permission:'hr.view'}},
 {path:'/hr/recruitment',component:HrRecruitment,meta:{auth:true,permission:'hr.view'}},
 {path:'/hr/employees',component:HrEmployees,meta:{auth:true,permission:'hr.view'}},
 {path:'/hr/employees/:id',component:HrEmployeeProfile,meta:{auth:true,permission:'hr.view'}},
 {path:'/hr/warnings',component:HrWarnings,meta:{auth:true,permission:'hr.view'}},
 {path:'/hr/evaluations',component:HrEvaluations,meta:{auth:true,permission:'hr.view'}},
 {path:'/hr/org-chart',component:HrOrgChart,meta:{auth:true,permission:'hr.view'}},
 {path:'/hr/attendance',component:HrAttendance,meta:{auth:true,permission:'hr.attendance'}},
 {path:'/hr/rosters',component:HrRosters,meta:{auth:true,permission:'hr.attendance'}},
 {path:'/hr/leaves',component:HrLeaves,meta:{auth:true,permission:'hr.leaves'}},
 {path:'/hr/final-settlements',component:HrFinalSettlements,meta:{auth:true,permission:'hr.view'}},
 {path:'/hr/reports',component:HrReports,meta:{auth:true,permission:'hr.reports'}},
 {path:'/hr/fuel',component:HrFuel,meta:{auth:true,permission:'hr.view'}},
 {path:'/hr/settings',component:HrSettings,meta:{auth:true,permission:'hr.settings'}},
 {path:'/my-hr',component:HrSelfService,meta:{auth:true,permission:'hr.ess'}},
 {path:'/payments',redirect:'/payment-vouchers'},
 {path:'/purchases/new',component:TransactionForm,props:{type:'purchases'},meta:{auth:true,permission:'purchases.create'}},
 {path:'/sales/new',component:TransactionForm,props:{type:'sales'},meta:{auth:true,permission:'sales.create'}},
 {path:'/reports',component:Reports,meta:{auth:true,permission:'reports.view'}},
 {path:'/users',component:UserAdministration,meta:{auth:true,permission:'users.manage'}},
 {path:'/company-settings',component:CompanySettings,meta:{auth:true,permission:'settings.manage'}},
 {path:'/product-settings',component:ProductCategories,meta:{auth:true,permission:'settings.manage'}},
 {path:'/companies',component:Companies,meta:{auth:true,permission:'companies.manage'}},
 {path:'/product-categories',redirect:'/product-settings'},
 {path:'/:pathMatch(.*)*',redirect:'/'},
];
const router=createRouter({history:createWebHistory(),routes});
router.beforeEach(to=>{
 networkState.routeLoading=true;
 const token=localStorage.getItem('token');
 if(to.meta.auth&&!token)return'/login';
 if(to.meta.permission&&!can(to.meta.permission)){
  const fallback=routes.find(route=>route.meta?.auth&&route.meta?.permission&&can(route.meta.permission));
  if(fallback&&fallback.path!==to.path)return fallback.path;
  // Let the page mount when cached permissions are missing. App.vue then
  // validates the token with /user and clears stale browser sessions safely.
  // Returning "/" here while already navigating to "/" creates a redirect loop.
  return true;
 }
 return true;
});
router.afterEach(()=>{
 setTimeout(()=>{networkState.routeLoading=false;},160);
});
export default router;
