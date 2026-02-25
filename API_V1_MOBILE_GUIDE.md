# Dowera Systems — Mobile API v1 Guide

This document is for frontend/mobile developers to integrate and test APIs using Postman (or any HTTP client).

## Base URL

- Local (XAMPP): `http://localhost/php-Dowera-Systems/api/v1/`

## Standard Response Format (All APIs)

Every API returns one of these shapes:

### Object data
```json
{
  "status": 200,
  "message": "OK",
  "data": {}
}
```

### List/array data
```json
{
  "status": 200,
  "message": "Data fetched",
  "data": []
}
```

## No-Null Policy (Frontend Note)

- APIs should not return `null` for fields.
- If a value is missing, API returns:
  - empty string `""` for text
  - `0` for numeric IDs
  - `false` for booleans
  - empty list `[]` for list endpoints with no rows
- If there are no rows, `message` will be: `"No data found"`.

## Authentication

### Login → Get Token

After login you will receive a token:
- Send it in every protected API request:
  - Header: `Authorization: Bearer <token>`

### Common Auth Errors

- `401 Unauthorized`: Token missing/invalid/expired.
- `403 Forbidden`: Token valid but no permission for that module/action.

## Postman Setup (Recommended)

Create Postman variables:
- `baseUrl` = `http://localhost/php-Dowera-Systems/api/v1/`
- `token` = (set after login)

Default headers for JSON requests:
- `Content-Type: application/json`
- `Authorization: Bearer {{token}}` (protected APIs only)

## API List

### Public APIs
- `GET locations.php`
- `POST login.php` (gets token)

### Protected APIs (Bearer token required)
- `POST logout.php`
- `GET permissions.php`
- `GET/POST profile.php`
- `GET ui_counts.php`
- `GET/POST notifications.php`
- `GET/POST dealers.php`
- `GET/POST architects.php`
- `GET/POST customers.php`
- `GET dealer_list.php`
- `POST add_dealer.php`
- `POST update_dealer.php`
- `POST delete_dealer.php`
- `GET architect_list.php`
- `POST add_architect.php`
- `POST update_architect.php`
- `POST delete_architect.php`
- `GET customer_list.php`
- `POST add_customer.php`
- `POST update_customer.php`
- `POST delete_customer.php`

---

# 1) Auth APIs

## 1.1 POST `login.php`

**Purpose**: Authenticate user and get token.

**Request**
- Method: `POST`
- URL: `{{baseUrl}}login.php`
- Body (raw JSON):
```json
{
  "username": "admin",
  "password": "YOUR_PASSWORD"
}
```

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "Login successful",
  "data": {
    "token": "YOUR_TOKEN",
    "user": {
      "id": 1,
      "username": "admin",
      "name": "Admin",
      "role": "admin",
      "role_name": "Admin",
      "profile_photo": ""
    }
  }
}
```

After login, call `GET permissions.php` (with Bearer token) to fetch role-based permissions.

**Failure Response (Example)**
```json
{
  "status": 401,
  "message": "Invalid credentials",
  "data": {}
}
```

## 1.2 POST `logout.php`

**Purpose**: Invalidate current token (logout).

**Request**
- Method: `POST`
- URL: `{{baseUrl}}logout.php`
- Headers:
  - `Authorization: Bearer {{token}}`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "Logout successful",
  "data": {}
}
```

---

# 2) Profile APIs

## 2.1 GET `profile.php`

**Purpose**: Get logged-in user profile details.

**Request**
- Method: `GET`
- URL: `{{baseUrl}}profile.php`
- Header: `Authorization: Bearer {{token}}`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "Profile retrieved",
  "data": {
    "user": {
      "id": 1,
      "username": "admin",
      "name": "Admin",
      "email": "",
      "phone": "",
      "role": "admin",
      "role_name": "Admin",
      "profile_photo": ""
    }
  }
}
```

## 2.2 POST `profile.php`

**Purpose**: Update logged-in user profile (JSON or multipart for photo).

**Request (JSON)**
- Method: `POST`
- URL: `{{baseUrl}}profile.php`
- Header: `Authorization: Bearer {{token}}`
- Body (raw JSON example):
```json
{
  "name": "New Name",
  "email": "new@email.com",
  "phone": "9999999999",
  "new_password": "new_password_optional"
}
```

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "Profile updated successfully",
  "data": {
    "user": {
      "name": "New Name",
      "email": "new@email.com",
      "phone": "9999999999",
      "profile_photo": ""
    }
  }
}
```

---

# 2.3 GET `permissions.php`

**Purpose**: Fetch current user-wise permissions (role based). Use this to control UI visibility (show/hide screens, buttons).

**Request**
- Method: `GET`
- URL: `{{baseUrl}}permissions.php`
- Header: `Authorization: Bearer {{token}}`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "Data fetched",
  "data": {
    "user": { "id": 1, "role_id": 2, "role_name": "Admin" },
    "permissions": { "dealers": { "view": true } },
    "permissions_flat": ["dealers.view"]
  }
}
```

---

# 3) Locations API (Public)

## 3.1 GET `locations.php?action=states&country_id=ID`

**Purpose**: Populate state dropdown by country.

**Request**
- Method: `GET`
- URL: `{{baseUrl}}locations.php?action=states&country_id=1`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "Data fetched",
  "data": [
    { "id": 1, "name": "Gujarat" }
  ]
}
```

## 3.2 GET `locations.php?action=cities&state_id=ID`

**Purpose**: Populate city dropdown by state.

**Request**
- Method: `GET`
- URL: `{{baseUrl}}locations.php?action=cities&state_id=1`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "OK",
  "data": [
    { "id": 1, "name": "Ahmedabad" }
  ]
}
```

---

# 4) UI Counts API

## 4.1 GET `ui_counts.php`

**Purpose**: Dashboard badge counts.

**Request**
- Method: `GET`
- URL: `{{baseUrl}}ui_counts.php`
- Header: `Authorization: Bearer {{token}}`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "OK",
  "data": {
    "pending_inquiries": 0,
    "due_followups": 0,
    "unread_notifications": 0
  }
}
```

---

# 5) Notifications API

## 5.1 GET `notifications.php?action=list&limit=N`

**Purpose**: Fetch latest notifications.

**Request**
- Method: `GET`
- URL: `{{baseUrl}}notifications.php?action=list&limit=12`
- Header: `Authorization: Bearer {{token}}`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "OK",
  "data": {
    "unread": 0,
    "notifications": []
  }
}
```

## 5.2 GET `notifications.php?action=unread_count`

**Purpose**: Get unread count only.

**Request**
- Method: `GET`
- URL: `{{baseUrl}}notifications.php?action=unread_count`
- Header: `Authorization: Bearer {{token}}`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "OK",
  "data": { "unread": 0 }
}
```

## 5.3 POST `notifications.php` (mark one read)

**Purpose**: Mark one notification read.

**Request**
- Method: `POST`
- URL: `{{baseUrl}}notifications.php`
- Header: `Authorization: Bearer {{token}}`
- Body (raw JSON):
```json
{ "action": "mark_read", "id": 1 }
```

**Success Response (Example)**
```json
{ "status": 200, "message": "OK", "data": {} }
```

## 5.4 POST `notifications.php` (mark all read)

**Purpose**: Mark all notifications read.

**Request**
- Method: `POST`
- URL: `{{baseUrl}}notifications.php`
- Header: `Authorization: Bearer {{token}}`
- Body (raw JSON):
```json
{ "action": "mark_all_read" }
```

**Success Response (Example)**
```json
{ "status": 200, "message": "OK", "data": {} }
```

---

# 6) Masters — Dealers

**Purpose**: Dealer master CRUD for mobile app.

You can use either:
- **Single endpoint style**: `dealers.php` with `"action"` in JSON (`list/get/create/update/delete`)
- **Separate endpoint style**: `dealer_list.php`, `add_dealer.php`, `update_dealer.php`, `delete_dealer.php` (no `"action"` required)

## 6.1 GET `dealers.php?action=list`

**Request**
- Method: `GET`
- URL:
  - `{{baseUrl}}dealers.php?action=list&page=1&per_page=20&active=1&q=`
- Header: `Authorization: Bearer {{token}}`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "OK",
  "data": {
    "items": [],
    "pagination": { "page": 1, "per_page": 20, "total": 0 }
  }
}
```

## 6.2 GET `dealers.php?action=get&id=ID`

**Request**
- Method: `GET`
- URL: `{{baseUrl}}dealers.php?action=get&id=1`
- Header: `Authorization: Bearer {{token}}`

**Success Response (Example)**
```json
{
  "status": 200,
  "message": "OK",
  "data": {
    "id": 1,
    "dealer_code": "",
    "dealer_name": "ABC Dealer",
    "contact_person": "",
    "phone": "9999999999",
    "alternate_phone": "",
    "email": "",
    "address": "",
    "country": "",
    "country_id": 1,
    "state_id": 1,
    "city_id": 1,
    "state": "",
    "city": "",
    "pincode": "",
    "gst_no": "",
    "territory": "",
    "assigned_to": 0,
    "remarks": "",
    "is_active": true,
    "created_by": 1,
    "created_at": "2026-01-01 10:00:00"
  }
}
```

## 6.3 POST `dealers.php` (Create)

**Request**
- Method: `POST`
- URL: `{{baseUrl}}dealers.php`
- Header: `Authorization: Bearer {{token}}`
- Body (raw JSON):
```json
{
  "action": "create",
  "dealer_code": "D-001",
  "dealer_name": "ABC Dealer",
  "phone": "9999999999",
  "country_id": 1,
  "state_id": 1,
  "city_id": 1,
  "is_active": 1
}
```

**Success Response (Example)**
```json
{ "status": 200, "message": "Dealer created", "data": { "id": 10 } }
```

## 6.4 POST `dealers.php?id=ID` (Update)

**Request**
- Method: `POST`
- URL: `{{baseUrl}}dealers.php?id=10`
- Header: `Authorization: Bearer {{token}}`
- Note: Send only the fields you want to change (missing fields are not cleared)
- Body (raw JSON):
```json
{
  "action": "update",
  "id": 10,
  "dealer_name": "ABC Dealer Updated",
  "is_active": 1
}
```

**Success Response (Example)**
```json
{ "status": 200, "message": "Dealer updated", "data": {} }
```

## 6.5 POST `dealers.php?id=ID` (Delete)

**Request**
- Method: `POST`
- URL: `{{baseUrl}}dealers.php?id=10`
- Header: `Authorization: Bearer {{token}}`
- Body (raw JSON):
```json
{ "action": "delete", "id": 10 }
```

**Success Response (Example)**
```json
{ "status": 200, "message": "Dealer deleted", "data": {} }
```

---

# 7) Masters — Architects

**Purpose**: Architect master CRUD.

Endpoints follow the same pattern as Dealers:
- List: `GET {{baseUrl}}architects.php?action=list&page=1&per_page=20&active=1&q=`
- Get: `GET {{baseUrl}}architects.php?action=get&id=1`
- Create: `POST {{baseUrl}}architects.php` with body `{ "action":"create", "architect_name":"...", ... }`
- Update: `POST {{baseUrl}}architects.php?id=1` with body `{ "action":"update", ... }`
- Delete: `POST {{baseUrl}}architects.php?id=1` with body `{ "action":"delete" }`

**Create Example**
```json
{
  "action": "create",
  "architect_code": "A-001",
  "architect_name": "Mr Architect",
  "firm_name": "My Firm",
  "phone": "9999999999",
  "is_active": 1
}
```

**Success Response (Example)**
```json
{ "status": 200, "message": "Architect created", "data": { "id": 5 } }
```

---

# 8) Masters — Customers

**Purpose**: Customer master CRUD.

Endpoints follow the same pattern as Dealers:
- List: `GET {{baseUrl}}customers.php?action=list&page=1&per_page=20&active=1&q=`
- Get: `GET {{baseUrl}}customers.php?action=get&id=1`
- Create: `POST {{baseUrl}}customers.php` with body `{ "action":"create", "customer_name":"...", ... }`
- Update: `POST {{baseUrl}}customers.php?id=1` with body `{ "action":"update", ... }`
- Delete: `POST {{baseUrl}}customers.php?id=1` with body `{ "action":"delete" }`

**Create Example**
```json
{
  "action": "create",
  "customer_code": "C-001",
  "customer_name": "Customer Name",
  "reference_name": "Ref Name (optional)",
  "phone": "9999999999",
  "is_active": 1
}
```

**Success Response (Example)**
```json
{ "status": 200, "message": "Customer created", "data": { "id": 7 } }
```

---

## Notes for Frontend Integration

- Always read: `status`, `message`, `data`.
- If `status !== 200`, show `message` to user (or handle based on status code).
- Use pagination from list APIs: `data.pagination`.
- For protected APIs: if you receive `401`, clear token and force re-login.
