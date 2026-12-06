<?php

define('ROLE_SUPER_ADMIN', 'SUPER_ADMIN');
define('ROLE_ADMIN', 'ADMIN');
// Branch Admin: a full admin whose world is a single branch. Same admin portal,
// but every list, detail page and action is filtered to users.branch_id — see
// current_branch_id() / require_branch_access() in includes/functions.php.
define('ROLE_BRANCH_ADMIN', 'BRANCH_ADMIN');
define('ROLE_TEACHER', 'TEACHER');
define('ROLE_STUDENT', 'STUDENT');
define('ROLE_PARENT', 'PARENT');

define('STATUS_ACTIVE', 'ACTIVE');
define('STATUS_INACTIVE', 'INACTIVE');
define('STATUS_SUSPENDED', 'SUSPENDED');

// Where Feedback (menu › Feedback) is emailed. Every message is also saved in
// the portal_feedback table, so nothing is lost if mail is down.
define('FEEDBACK_EMAIL', 'henryying6001@gmail.com');
