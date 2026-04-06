# Dowera Systems — Postman Guide (API v1)

Use this file to test **all API v1 endpoints** in Postman with **one-time setup** (token + common params).

## 1) One-time Postman setup (Recommended)

### 1.1 Create Environment (example: `Dowera Local`)

Add these variables:

- `baseUrl` = `http://localhost/php-Dowera-Systems/api/v1/`
- `token` = *(empty at start)*
- `id` = `1` *(for get/update/delete testing)*
- `q` = *(empty)*
- `page` = `1`
- `per_page` = `20`
- `active` = `1`

### 1.2 Create a Collection (example: `Dowera API v1`)

In the collection **Authorization** tab:

- Type: **Bearer Token**
- Token: `{{token}}`

In the collection **Headers** (or at request-level if you prefer):

- `Content-Type`: `application/json`

Now you don’t need to manually add Authorization header in every request.

## 2) Login once (auto-save token)

### 2.1 Request: `POST {{baseUrl}}login.php`

Body → raw → JSON:
```json
{ "username": "admin", "password": "YOUR_PASSWORD" }
```

Tests tab (saves token into environment):
```javascript
const json = pm.response.json();
if (json && json.data && json.data.token) {
  pm.environment.set("token", json.data.token);
}
```

After this, all protected APIs work automatically using `{{token}}`.

## 3) Check role/permissions (recommended before testing masters)

### 3.1 Request: `GET {{baseUrl}}permissions.php`

Expected:
- `200` if token is valid
- `401` if token missing/expired

Use permissions to confirm what actions your role can do:
- Dealers: `dealers.view`, `dealers.add`, `dealers.edit`, `dealers.delete`
- Architects: `architects.view`, `architects.add`, `architects.edit`, `architects.delete`
- Customers: `customers.view`, `customers.add`, `customers.edit`, `customers.delete`

If an action is not allowed you will get:
- `403 Forbidden`

## 4) How to test Masters (Dealers / Architects / Customers)

There are **two styles** available:

### Style A) Single endpoint (action-based)

Example: `dealers.php` / `architects.php` / `customers.php`

- List:
  - `GET {{baseUrl}}dealers.php?action=list&page={{page}}&per_page={{per_page}}&active={{active}}&q={{q}}`
- Get:
  - `GET {{baseUrl}}dealers.php?action=get&id={{id}}`
- Create:
  - `POST {{baseUrl}}dealers.php`
  - Body JSON must include `"action":"create"`
- Update:
  - `POST {{baseUrl}}dealers.php`
  - Body JSON must include `"action":"update"` and `"id": {{id}}`
  - Send only the fields you want to change (missing fields are not cleared)
- Delete:
  - `POST {{baseUrl}}dealers.php`
  - Body JSON must include `"action":"delete"` and `"id": {{id}}`

### Style B) Separate endpoints (recommended for mobile)

These endpoints internally call the master files and enforce the **same permissions**:

Dealers:
- List: `GET {{baseUrl}}dealer_list.php?page={{page}}&per_page={{per_page}}&active={{active}}&q={{q}}`
- Create: `POST {{baseUrl}}add_dealer.php`
- Update: `POST {{baseUrl}}update_dealer.php`
- Delete: `POST {{baseUrl}}delete_dealer.php`

Architects:
- List: `GET {{baseUrl}}architect_list.php?page={{page}}&per_page={{per_page}}&active={{active}}&q={{q}}`
- Create: `POST {{baseUrl}}add_architect.php`
- Update: `POST {{baseUrl}}update_architect.php`
- Delete: `POST {{baseUrl}}delete_architect.php`

Customers:
- List: `GET {{baseUrl}}customer_list.php?page={{page}}&per_page={{per_page}}&active={{active}}&q={{q}}`
- Create: `POST {{baseUrl}}add_customer.php`
- Update: `POST {{baseUrl}}update_customer.php`
- Delete: `POST {{baseUrl}}delete_customer.php`

## 5) Body examples (copy/paste)

### 5.1 Add Dealer (`POST add_dealer.php`)
```json
{
  "dealer_code": "D-001",
  "dealer_name": "ABC Dealer",
  "phone": "9999999999",
  "country_id": 1,
  "state_id": 1,
  "city_id": 1,
  "is_active": 1
}
```

### 5.2 Update Dealer (`POST update_dealer.php`)
```json
{
  "id": {{id}},
  "dealer_name": "ABC Dealer Updated"
}
```

### 5.3 Delete Dealer (`POST delete_dealer.php`)
```json
{ "id": {{id}} }
```

### 5.4 Add Architect (`POST add_architect.php`)
```json
{
  "architect_code": "A-001",
  "architect_name": "Mr Architect",
  "firm_name": "My Firm",
  "phone": "9999999999",
  "country_id": 1,
  "state_id": 1,
  "city_id": 1,
  "is_active": 1
}
```

### 5.5 Add Customer (`POST add_customer.php`)
```json
{
  "customer_code": "C-001",
  "customer_name": "Mr Customer",
  "phone": "9999999999",
  "country_id": 1,
  "state_id": 1,
  "city_id": 1,
  "is_active": 1
}
```

## 6) Other APIs (quick checks)

- Locations (public):
  - `GET {{baseUrl}}locations.php?action=countries`
  - `GET {{baseUrl}}locations.php?action=states&country_id=1`
  - `GET {{baseUrl}}locations.php?action=cities&state_id=1`
- Profile (protected):
  - `GET {{baseUrl}}profile.php`
  - `POST {{baseUrl}}profile.php` with JSON body
- Notifications (protected):
  - `GET {{baseUrl}}notifications.php`
  - `POST {{baseUrl}}notifications.php` with JSON `{ "action": "mark_all_read" }`
- UI counts (protected):
  - `GET {{baseUrl}}ui_counts.php`

## 7) Inquiries
 
 ### 7.1 List Inquiries
 `GET {{baseUrl}}inquiry_list.php?page={{page}}&per_page={{per_page}}&q={{q}}`
 
 ### 7.2 Create Inquiry (`POST add_inquiry.php`)
 ```json
 {
   "lead_type": "Direct",
   "source_id": 1,
   "client_name": "Sample Client",
   "client_mobile_no": "9988776655",
   "client_contact_person": "Mr. Manager",
   "client_contact_person_mobile_no": "9988776644",
   "inquiry_date": "2024-04-06",
   "notes": "Test inquiry"
 }
 ```
 
 ### 7.3 Update Inquiry (`POST update_inquiry.php`)
 ```json
 {
   "id": {{id}},
   "client_name": "Sample Client Updated",
   "status": "Follow-up"
 }
 ```
 
 ### 7.4 Delete Inquiry (`POST delete_inquiry.php`)
 ```json
 { "id": {{id}} }
 ```
 
 ## 8) Logout
 
 `POST {{baseUrl}}logout.php`
 
 After logout, protected APIs should return `401 Unauthorized` until you login again.
