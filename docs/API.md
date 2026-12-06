# API reference
Base URL `http://localhost:8000/api`. Send `Accept: application/json`. Protected routes need
`Authorization: Bearer <token>`. JSON is camelCase and unwrapped (matches the React types).

Errors: `401 {code:"unauthenticated"}`, `403 {code:"forbidden"|"hotel_suspended"}`, `404 {code:"not_found"}`
(also for another hotel's record), `422 {message, errors:{field:[...]}}` for validation.

## Public
| Method | URL | Body → Result |
|---|---|---|
| POST | /auth/login | `{email,password}` → `{token,user}` (10/min limit) |

## Any logged-in user
| GET | /auth/me | user |
| POST | /auth/logout | 204 |
| GET | /plans | Plan[] |

## Super Admin (`role:super_admin`)
| GET/POST | /hotels | list / create hotel + owner login (needs `ownerPassword`) |
| GET/PATCH/DELETE | /hotels/{id} | PATCH `{status:"suspended"}` suspends. DELETE removes the hotel and ALL its data, only allowed while suspended |
| PATCH | /hotels/{id}/owner | change the owner's `ownerName` / `ownerEmail` (login e-mail) |
| POST | /hotels/{id}/owner/reset-password | new temporary password, returned once `{temporaryPassword}`; owner is logged out |
| GET | /users | all users |
| GET | /platform/stats, /platform/activity | dashboard data |
| POST | /plans | create a plan `{name, priceMonthly, maxUsers}`; the id is made from the name |
| PATCH/DELETE | /plans/{id} | edit a plan / delete it (422 while a hotel uses it or it is the default plan) |
| GET/PATCH | /platform/settings | `platformName, supportEmail, supportPhone, defaultCurrency, defaultPlanId, trialDays` |

## Hotel Owner (`role:hotel_owner`, hotel active) — all rows limited to the owner's hotel
| Resource | URLs | Notes |
|---|---|---|
| Dashboard | GET /dashboard | DashboardService (partly TODO) |
| Own hotel | GET/PATCH /my-hotel | settings |
| Bookings | apiResource /bookings; POST /bookings/{id}/payments, /cancel | filters `status,eventType,shift,hallName,eventDate`; 422 if hall taken or date is in the past. POST/PATCH responses carry an extra top-level `requisition` `{status: issued\|shortage\|draft\|none, shortages[]}`: a confirmed booking with a menu takes its stock automatically (recalculated when guests/menu change, restored on cancel/delete) |
| Requisition | GET /bookings/{id}/requisition; POST …/requisition/issue | issue is idempotent and all-or-nothing (shortage → nothing taken) |
| Halls, Menus | apiResource /halls, /menus | menu = `{name, pricePerPerson, ingredients:[{inventoryItemId, perPerson}]}`, at least 1 ingredient; DELETE refused (422) while a booking uses the menu |
| Inventory | apiResource /inventory-items | quantity only via stock endpoints |
| Stock | GET /stock-movements; POST /stock-movements/in, /out, /spoilage | 422 when stock too low |
| Employees | apiResource /employees | filters `status,department` |
| Salaries | apiResource /salary-payments | unique per employee+month; filters `month,employeeId,status` |
| Partners | apiResource /partners; POST /partners/{id}/transactions | withdrawal ≠ expense |
| Loans | apiResource /loans; POST /loans/{id}/repayments | filter `type` |
| Expenses | apiResource /expenses | filter `category`; category is free text (max 60), owner can type any |
| External income | apiResource /external-income | |
| Reports | GET /reports/profit-loss?year=&month= | detailed profit/loss (month optional = whole year). `bookings[]` = per booking {bookedTotal, foodCost (stock served, `foodIssued` false = estimate), remaining}; `totals.bookingsProfit` = Σ remaining; `profit` = bookingsProfit + externalIncome − expenses − salaries. Also externalIncome, expensesByCategory (with entries), salaries, stockPurchases (info only, not a cost) |

`apiResource` = GET list, POST create, GET one, PUT/PATCH update, DELETE.

---

## Update: users & permissions, event completion, per-event profit

**Staff users (Spatie permissions)** - owner only. Max `MAX_STAFF_USERS` (3).
- `GET /api/staff` -> `{data:[...], limit, used, remaining}`; `GET /api/staff/permissions` -> all permission names
- `POST /api/staff` `{name,email,password,permissions:["bookings.view","expenses.manage"]}` -> 201 (422 `limit` when full)
- `PATCH /api/staff/{id}`, `DELETE /api/staff/{id}`
- Permissions are `<module>.view` / `<module>.manage` for: dashboard, bookings, halls, menus, inventory, employees, salaries, partners, loans, expenses, income, reports. `manage` implies `view`. Missing permission -> 403 `{code:"permission_denied"}`.
- `GET /api/auth/me` returns `permissions` (owner: all).

**Booking additions**
- fields: `completedAt`, `vendorName`, `extras: [{label, amount}]` (new events start with "Hall rent" and "Other charges"), `serviceShares`
- `POST /api/bookings/{id}/complete {actualGuestCount?}` (not draft/cancelled, event date <= today) saves each eligible active employee's equal share of `serviceCharge x hotel.serviceChargePercent%`
- `POST /api/bookings/{id}/reopen` removes the saved shares
- `GET /api/bookings/{id}/profit-loss` -> the profit/loss lines of one event

**Formula**
event revenue = client total - vendor share (`photographyPrice x vendorSharePercent%`, default 50)
event profit = event revenue + extras - food cost - service charge shares
net profit = sum(event profits) - office expenses (expenses + base salaries) (+ external income, shown separately)

**Hotel settings**: `serviceChargePercent` (default 10), `vendorSharePercent` (default 50) via `PATCH /api/my-hotel`.

---

## Update 2: cash payments, refunds, audit log, backups, export, subscription

**Payments (cash only)** `POST /api/bookings/{id}/payments {date, amount, method?:"cash", note?}` - 422 when the amount is more than `remaining`, or the booking is cancelled/draft. Stores `method` and `received_by`. Bookings now also return `total`, `received`, `remaining`, `refundAmount`, `cancelReason`.

**Cancel** `POST /api/bookings/{id}/cancel {refundAmount?, reason?}` - refund 0..received (default 0). The money that is kept is booked as external income "Cancelled booking BK-... - deposit kept". A second cancel does nothing.

**Audit log (owner only)** `GET /api/audit-logs?event=&subjectType=&userId=&q=&from=&to=&page=&perPage=` -> `{data:[{id,at,user,event,subjectType,subjectId,label,old,new,ip}], meta:{page,perPage,total,lastPage}}`. Written automatically by the `Auditable` trait (bookings, payments, halls, menus, stock, employees, salaries, partners, loans, expenses, income), plus staff users, hotel settings, logins, backups, exports.

**Backups (owner only)** `GET /api/backups`, `POST /api/backups`, `GET /api/backups/{id}/download` (.json.gz), `DELETE /api/backups/{id}`. `php artisan hotel:backup [--hotel=ID]` runs every night at 02:00 (needs the scheduler: `* * * * * php artisan schedule:run`). Newest `BACKUP_KEEP` (7) automatic backups are kept. A `before_delete` backup is made when the Super Admin deletes a hotel. Files: `storage/app/backups/{hotelId}/`.

**Export (owner only)** `GET /api/export` (ZIP of CSV files), `GET /api/export/{dataset}` (CSV). Datasets: bookings, booking_payments, booking_extras, service_charge_shares, halls, menus, inventory_items, stock_movements, employees, salary_payments, partners, partner_transactions, loans, loan_repayments, hawalas, hawala_additions, expenses, external_income.

**Subscription (cash)** `hotels.subscription_ends_at` (null = no end). New hotels get today + `trialDays`. After that date login and every API call answer HTTP 402 `{code:"subscription_expired"}`. Super Admin extends it with `PATCH /api/hotels/{id} {subscriptionEndsAt}` after receiving the cash. Hotel JSON has `subscriptionEndsAt` and `daysLeft`.

**Plan limit** staff allowed = min(3, plan.maxUsers - 1).

**Other** `POST/DELETE /api/my-hotel/logo` (needs `php artisan storage:link`), `POST /api/auth/forgot-password`, `POST /api/auth/reset-password`, `GET /api/public/platform`, optional pagination `?perPage=` on every list, partners' active shares <= 100%.

## Security hardening (Dec 2026)
- `POST /api/auth/logout` deletes the token used for the request on the server; the token returns 401 afterwards.
- Tokens expire after `SANCTUM_EXPIRATION` minutes (default 10080 = 7 days).
- E-mails are trimmed + lower-cased on every API request (`NormalizeEmails`) and in the `User` model; login is case-insensitive.
- With `APP_DEBUG=false`, unexpected errors answer `500 {"message":"Server error. Please try again later.","code":"server_error"}` with no trace.
- Responses carry `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Cache-Control: no-store` (+ HSTS on HTTPS).
