---
paths:
  - 'app/Filament/Resources/Leads/**, app/Support/LeadListingPeriod.php, app/Filament/Actions/ListingStatusPicker.php'
---

# Leads

## My Leads listing: leads added in the topbar period, narrowed by the status beside "Export Leads"
User decision 2026-11-24, matching My Customers (.ai/rules/customers.md). App\Support\LeadListingPeriod::apply() is the single scope for the listing and therefore its export: leads whose created_at is in SelectedMonth::range(), narrowed to ListLeads::$leadStatus (URL `?status=`). Choices are LeadStatusCatalog::all() plus "Other" (null or any value outside that list — old imports hold free text such as "after 7PM"), so the statuses add up to "All statuses". The button is App\Filament\Actions\ListingStatusPicker, shared with My Customers: an ActionGroup whose items are named "<property>_<Str::slug(status, '_')>" (leadStatus_call_back, customerStatus_sanctioned), store the choice on the page property and reset the page; it hides itself on components without that property. The table description states the period and status. Covered by tests/Feature/SelectedPeriodListingExportTest.php.

## Lead statuses and their reasons are Admin-managed lists read through LeadStatusCatalog
User decision 2026-12-31: the status dropdown (lead_statuses) and the dependent "Why ...?" dropdown (lead_status_reasons) are edited by the Admin in Leads → Lead Statuses. Never hardcode a status list: use App\Support\LeadStatusCatalog::current() (options() for forms, all() for filters, closed(), allowsConversion(), reasonOptions(), requiresReason()); it is scoped per request and retired on model writes, so call LeadStatusCatalog::forget() after a raw query update. Forms use LeadStatusFields::status()/reason(). leads.status_reason and follow_ups.status_reason store the TEXT, like status, so deleting or renaming an option never changes logged history; any code writing a new status must write status_reason too (null when the status changes). Built-in rows (is_system) are named in code (bureau check, reports, conversion): they can be hidden, not renamed or deleted. Added statuses are deletable only while unused. Covered by tests/Feature/LeadStatusReasonTest.php.
