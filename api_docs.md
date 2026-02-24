# Dowera API v1 Documentation

This documentation is for the Flutter mobile application developer.

## General Information
- **Base URL**: `https://your-domain.com/api/v1/` (Replace with your actual server URL)
- **Response Format**: All responses are returned in JSON format.
- **Authentication**: Token-based. After login, all protected endpoints require the header:
  `Authorization: Bearer <your_token>`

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
  "success": true,
  "message": "Login successful",
  "token": "7b30666e02fd...",
  "user": {
    "id": 1,
    "username": "admin",
    "name": "Super Admin",
    "role": "super_admin",
    "role_name": "Super Admin",
    "profile_photo": "https://your-domain.com/assets/uploads/profiles/..."
  }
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
  "success": true,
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
  "success": true,
  "message": "Profile updated successfully",
  "user": {
    "name": "New Name",
    "email": "new@email.com",
    "phone": "...",
    "profile_photo": "..."
  }
}
```
