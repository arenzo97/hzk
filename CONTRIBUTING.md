# Contributing to Project Hezekiah

Thanks for helping out! Bug reports, ideas and pull requests are all welcome.

## Getting started

1. Fork the repo and create a branch from `main`.
2. Follow the [Quick start](README.md#quick-start-local) to run the stack locally with Docker.
3. Make your change, with tests where it makes sense.
4. Run the backend tests inside Docker:

   ```bash
   docker compose exec -T backend php artisan test
   ```

5. Open a pull request and fill in the template.

## Guidelines

- Keep pull requests focused on one change.
- Write tests first where you can, so the change is covered.
- Keep docs generic: describe what Project Hezekiah does, not one particular deployment.

## Licence

By contributing, you agree that your contributions are licensed under the [MIT License](LICENSE), the same licence as the project.
