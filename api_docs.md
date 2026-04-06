# Dowera API v1 Documentation

This documentation is for the Flutter mobile application developer.

## General Information
- **Base URL**: `https://your-domain.com/api/v1/` (Replace with your actual server URL)
- **Response Format**: All responses are returned in JSON format.
- **Strict Format**: `{ "status": 200, "message": "...", "data": { ... } }`
- **No Nulls**: All fields return empty strings `""` instead of `null`.
- **Authentication**: Token-based. After login, all protected endpoints require the header:
  `Authorization: Bearer <your_token>`

---

## 📋 Inquiries

### GET /inquiry_list.php?q=&status=&type=&page=1&per_page=20
Returns inquiries list with pagination and filtering.
*Requires Authorization Header*

**Query Params:**
- `q`: Search query (searches in inquiry no, dealer/architect/customer names, client fields, etc.)
- `status`: Filter by status name (e.g., "New", "Follow-up")
- `type`: Filter by lead type
- `from_date` / `to_date`: Filter by inquiry date range
- `client_name`: Filter by client name
- `client_mobile_no`: Filter by client mobile

**Success Response (200 OK):**
```json
{
  "status": 200,
  "message": "OK",
  "data": {
    "items": [
      {
        "id": 123,
        "inquiry_no": "INQ-2024-0001",
        "lead_type": "Dealer",
        "client_name": "...",
        "client_mobile_no": "...",
        "client_contact_person": "...",
        "client_contact_person_mobile_no": "...",
        "status": "New",
        "inquiry_date": "2024-04-06"
      }
    ],
    "pagination": { "page": 1, "per_page": 20, "total": 1, "total_pages": 1 }
  }
}
```

### POST /add_inquiry.php
Creates a new inquiry.
*Requires Authorization Header*

**Request Body (JSON):**
```json
{
  "lead_type": "Direct",
  "source_id": 1,
  "client_name": "ABC Corp",
  "client_mobile_no": "9876543210",
  "client_contact_person": "John Doe",
  "client_contact_person_mobile_no": "9876543211",
  "inquiry_date": "2024-04-06",
  "notes": "Interested in premium products"
}
```

### POST /update_inquiry.php
Updates an existing inquiry.
*Requires Authorization Header*

**Request Body (JSON):**
```json
{
  "id": 123,
  "status": "Follow-up",
  "client_name": "ABC Corp Updated"
}
```

### POST /delete_inquiry.php
Deletes an inquiry (sets is_active=0).
*Requires Authorization Header*

**Request Body (JSON):**
```json
{ "id": 123 }
```

---

## 🔐 Authentication

### POST /login.php
Authenticates a user and returns a session token.

**Request Body (JSON):**
```json
{
  "username": "admin",
  "password": "your_password"
}
```

**Success Response (200 OK):**
```json
{
  "status": 200,
  "message": "Login successful",
  "data": {
    "token": "7b30666e02fd...",
    "user": {
      "id": 1,
      "username": "admin",
      "name": "Super Admin",
      "role": "super_admin",
      "role_name": "Super Admin",
      "profile_photo": "https://your-domain.com/assets/uploads/profiles/..."
    },
    "permissions": {},
    "permissions_flat": []
  }
}
```

### POST /logout.php
Invalidates the current session token.
*Requires Authorization Header*

**Success Response (200 OK):**
```json
{
  "status": 200,
  "message": "Logout successful",
  "data": {}
}
```

---

## 👤 Profile

### GET /profile.php
Retrieves the logged-in user's profile details.
*Requires Authorization Header*

**Success Response (200 OK):**
```json
{
  "status": 200,
  "message": "Profile retrieved",
  "data": {
    "user": {
      "id": 1,
      "username": "admin",
      "name": "Super Admin",
      "email": "admin@dowerasystems.com",
      "phone": "1234567890",
      "role": "super_admin",
      "role_name": "Super Admin",
      "profile_photo": "..."
    }
  }
}
```

### POST /profile.php
Updates the logged-in user's profile.
*Requires Authorization Header*

**Request Body (JSON or Multipart/Form-Data):**
- `name` (string)
- `email` (string)
- `phone` (string)
- `new_password` (string, optional)
- `profile_photo` (file, optional)

**Success Response (200 OK):**
```json
{
  "status": 200,
  "message": "Profile updated successfully",
  "data": {
    "user": {
      "name": "New Name",
      "email": "new@email.com",
      "phone": "...",
      "profile_photo": "..."
    }
  }
}
```

---

## 🔑 Permissions

### GET /permissions.php
Returns user-wise permissions (role based).
*Requires Authorization Header*

---

## 📍 Locations

### GET /locations.php?action=states&country_id=1
Returns states for a country.

**Success Response (200 OK):**
```json
{
  "status": 200,
  "message": "OK",
  "data": [
    { "id": 1, "name": "Gujarat" }
  ]
}
```

### GET /locations.php?action=cities&state_id=1
Returns cities for a state.

---

## 🔔 Notifications

### GET /notifications.php?action=list&limit=12
Returns notifications list.
*Requires Authorization Header*

**Success Response (200 OK):**
```json
{
  "status": 200,
  "message": "OK",
  "data": {
    "unread": 3,
    "notifications": []
  }
}
```

### POST /notifications.php?action=mark_read&id=123
Marks a single notification as read.
*Requires Authorization Header*

### POST /notifications.php?action=mark_all_read
Marks all notifications as read.
*Requires Authorization Header*

### GET /notifications.php?action=unread_count
Returns unread count only.
*Requires Authorization Header*

---

## 📊 UI Counts

### GET /ui_counts.php
Counts for dashboard badges.
*Requires Authorization Header*

---

## 🏢 Masters — Dealers

### GET /dealers.php?action=list
*Requires Authorization Header*

### GET /dealers.php?action=get&id=123
*Requires Authorization Header*

### POST /dealers.php (action=create)
*Requires Authorization Header*

### POST /dealers.php (action=update&id=123)
*Requires Authorization Header*

### POST /dealers.php (action=delete&id=123)
*Requires Authorization Header*

---

## 🏛️ Masters — Architects

### GET /architects.php?action=list
*Requires Authorization Header*

### GET /architects.php?action=get&id=123
*Requires Authorization Header*

### POST /architects.php (action=create)
*Requires Authorization Header*

### POST /architects.php (action=update&id=123)
*Requires Authorization Header*

### POST /architects.php (action=delete&id=123)
*Requires Authorization Header*

---

## 👥 Masters — Customers

### GET /customers.php?action=list
*Requires Authorization Header*

### GET /customers.php?action=get&id=123
*Requires Authorization Header*

### POST /customers.php (action=create)
*Requires Authorization Header*

### POST /customers.php (action=update&id=123)
*Requires Authorization Header*

### POST /customers.php (action=delete&id=123)
*Requires Authorization Header*
