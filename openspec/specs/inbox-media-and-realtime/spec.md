# inbox-media-and-realtime Specification

## Purpose
Enforces secure tenant-scoped media streaming without query-string bearer token leaks, optimizes operator inbox polling according to browser tab visibility, and provides smooth pagination for browsing earlier conversation message history.

## Requirements

### Requirement: Media endpoints reject raw account tokens in query parameters
The system SHALL reject media streaming requests that supply account bearer or personal access tokens via URL query parameters. Media streaming SHALL require standard authenticated headers (session cookie or Authorization header) or verified short-lived signed URLs.

#### Scenario: Query string personal access token is rejected
- **WHEN** an unauthenticated request provides an account token in `?token=` or `?api_token=` query parameters
- **THEN** the system rejects the request with an HTTP 401 Unauthorized status and does not stream the media file

#### Scenario: Authenticated request with header succeeds
- **WHEN** an authenticated user belonging to the conversation's tenant requests media with valid authorization headers
- **THEN** the system streams the media file with an HTTP 200 status and `X-Content-Type-Options: nosniff`

### Requirement: Media file access enforces tenant boundary and directory traversal protection
The system SHALL verify that requested media belongs strictly to the authenticated tenant and that the resolved file path resides entirely within designated storage disks without traversing outside approved directories.

#### Scenario: Cross-tenant media access is blocked
- **WHEN** an authenticated operator from Business A attempts to access media belonging to a conversation owned by Business B
- **THEN** the system rejects the request with an HTTP 403 or 404 error without disclosing file existence

#### Scenario: Path traversal attempt is rejected
- **WHEN** a media request contains directory traversal sequences such as `../` in stored paths
- **THEN** the system fails closed with an HTTP 404 or 400 error and refuses to read files outside designated storage directories

### Requirement: Inbox polling adapts to tab visibility and idle state
The inbox client SHALL pause or back off polling intervals when the operator browser tab is hidden, and trigger an immediate catch-up query upon returning to active visibility.

#### Scenario: Background tab pauses polling
- **WHEN** the operator switches away from the inbox tab and `document.visibilityState` becomes `hidden`
- **THEN** active short-interval polling is suspended or backed off to conserve server resources

#### Scenario: Foreground tab triggers immediate catch-up
- **WHEN** the operator returns to the inbox tab and `document.visibilityState` becomes `visible`
- **THEN** the client immediately triggers a catch-up refetch and restores active polling rates

### Requirement: Message threads support older history pagination
The inbox client SHALL allow incremental retrieval of older historical messages across pages and prepend them to the conversation thread while preserving the operator's view position.

#### Scenario: Older messages prepended without losing scroll
- **WHEN** an operator triggers loading older messages for a conversation with more than one page of history
- **THEN** earlier messages are fetched and prepended to the thread list in chronological order while maintaining the viewport position

#### Scenario: Complete history reached
- **WHEN** all historical pages of a conversation have been loaded
- **THEN** the UI reflects that the beginning of the conversation history has been reached and stops offering further page loads
