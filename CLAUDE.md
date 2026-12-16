# Code comments

Write a comment only when the code cannot say it. Do not write a comment that repeats the code.

Write a comment for a reader who never saw the old code. Do not explain why the code does not do what an earlier version did. The commit message holds that history.

Name the exact case in the comment. Do not write "can be missing" or "sometimes". Write when and why it happens.

State what the code protects against, when that is not clear from the code. Do not describe only where the data comes from.

# Branches and releases

Commit all changes to `main`. A push to `main` does not go live.

The plugin goes live only when a tagged version is deployed to the WordPress.org SVN with `php deploy.php $username`. See `deploy.md`.
