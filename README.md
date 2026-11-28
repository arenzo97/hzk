# Project Hezekiah

This project demonstrates a modern web application architecture featuring a powerful **FilamentPHP-based Content Management System (CMS)** as the backend, providing a robust API, and a fast, flexible **Astro-based frontend** for rendering content. The entire stack is containerized using **Docker Compose** for easy setup and development.

---

## 🚀 Project Overview

This application serves as a content platform where administrators can manage various types of pages and associated featured links through an intuitive Filament admin panel. The content is then consumed by an Astro frontend, which dynamically renders pages using **Server-Side Rendering (SSR)** to ensure content freshness without requiring a frontend rebuild on every backend update.

---

## 💡 Key Technologies

### Backend:

* **Laravel**: PHP Framework for the API and CMS logic.
* **FilamentPHP**: A TALL stack-based admin panel for Laravel, providing an elegant interface for content management (Pages, Featured Links).
* **PostgreSQL/MySQL**: Database for storing content.
* **Nginx**: Edge router: serves Laravel on `admin.<domain>` and proxies `<domain>` / `*.<domain>` to Astro.

### Frontend:

* **Astro**: A modern static site builder that supports various rendering strategies (SSG, SSR, Hybrid). Configured for SSR in this project for dynamic content.
* **Tailwind CSS**: A utility-first CSS framework for rapid and responsive UI development.

### Containerization:

* **Docker & Docker Compose**: For defining and running multi-container Docker applications, ensuring a consistent development and production environment.

---

## 📁 Project Structure

The project is organized into distinct services managed by Docker Compose:

* `backend/`: Contains the Laravel application, including:
    * Filament Admin Panel
    * API endpoints for pages (`/api/pages`), featured links (`/api/pages/{id}/featured`) and collection posts (`/api/pages/{slug}/entries`, `/api/pages/{slug}/entries/{entry}`) and organisation settings (`/api/settings`).
    * Database migrations and models (`Page`, `FeaturedLink`).
* `frontend/`: Contains the Astro application, including:
    * `src/pages/[slug].astro`: The dynamic route for rendering individual pages.
    * `src/layouts/BaseLayout.astro`: The foundational HTML structure.
    * `src/layouts/BasicPageLayout.astro`: A general-purpose layout for standard content pages.
    * `src/layouts/FeaturePageLayout.astro`: A specialized layout for "feature" type pages, including unique styling and dynamic featured links.
    * `src/components/`: Reusable Astro components (e.g., Header, Footer, Container).
    * `src/styles/global.css`: Tailwind 4 theme and global styles.
    * `src/lib/api.ts`: Server-side API client (`API_URL`).
    * `public/`: Static assets like `favicon.svg`.
* `docker-compose.yml`: Defines the services (backend, frontend, database, Nginx) and their configurations.

---

## ✨ Core Features

### 1. Filament CMS (Backend)

* **Page Management**: Create, edit, and delete various types of pages.
* **Homepage Flag**: A homepage toggle to designate a specific page as the site's homepage.
* **Page Types**: Pages can be assigned a type (e.g., `basic`, `feature`) using ToggleButtons in the admin form.
  * **Featured Links (for Feature Pages)**:
    * A **Repeater field** on "feature" type pages allows administrators to add multiple "Featured Links".
    * Each featured link has an **internal name, a public-facing label, and a URL**.
      
* **Site Settings** (Settings → Site settings): organisation-wide homepage subtitle, highlights (up to 6 cards), banner image and favicon. Images are picked from, or uploaded to, Files & media. Access needs the `View:SiteSettings` Shield permission.

### 2. Astro Frontend (SSR)

* **Dynamic Page Routing**: The `src/pages/[slug].astro` route handles all content pages dynamically.
* **Server-Side Rendering (SSR)**:
    * Astro is configured with `output: 'server'` and `@astrojs/node` adapter.
    * Page content and metadata are fetched from the Laravel API (`${API_URL}/pages/{slug}`, default `http://web/api`) on the server-side for each request. This ensures content is always fresh without needing a frontend rebuild.
* **Conditional Layouts**:
    * `[slug].astro` dynamically selects `BasicPageLayout` or `FeaturePageLayout` based on the `type` property of the fetched page data.
* **Featured Links Display**:
    * `FeaturePageLayout.astro` fetches featured links for the specific page (`/api/pages/{pageId}/featured`).
    * These links are displayed as a responsive 2-column grid of buttons between the page title and the main content.
* **Animations & Styling**:
    * `FeaturePageLayout.astro` applies specific CSS animations (fade-in, scale-up) and a serif font to the page title and content.
* **Styles**: Tailwind 4 via `@tailwindcss/vite`; global styles live in `src/styles/global.css` and are bundled by Astro.

---

## ⚙️ Setup Instructions

1.  **Clone the Repository**: (Assuming a project root containing `backend/`, `frontend/`, and `docker-compose.yml`)

    ```bash
    git clone <your-repo-url>
    cd <your-project-root>
    ```

2.  **Environment Configuration**:

    * **Backend (`backend/.env`)**:

        ```env
        APP_NAME="Filament CMS"
        APP_ENV=local
        APP_KEY= # Generate with `php artisan key:generate`
        APP_DEBUG=true
        APP_URL=http://admin.hzk.test   # set by docker-compose from APP_DOMAIN

        DB_CONNECTION=pgsql # Or mysql
        DB_HOST=db
        DB_PORT=5432 # Or 3306 for MySQL
        DB_DATABASE=your_database_name
        DB_USERNAME=your_db_user
        DB_PASSWORD=your_db_password

        # ... other Laravel configs
        ```

    * **Frontend**: no `.env` needed. Server-side API calls use `API_URL` (set in `docker-compose.yml`, default `http://web/api`).

    * **Local domain (optional, `.env` next to `docker-compose.yml`)**: the stack is served on `hzk.test` by default. Use any other `.test` name with `APP_DOMAIN=myapp.test`.

3.  **Point the local domain at your machine (one-off)**: nginx routes by hostname, like the AWS setup (`docs/aws/`):

    | URL | Serves |
    |---|---|
    | `http://hzk.test`, `http://www.hzk.test`, any `*.hzk.test` | Astro frontend |
    | `http://admin.hzk.test` | Filament admin (`/` redirects to `/admin`) |

    Wildcard DNS on Linux with systemd-resolved >= 258 (asks for sudo, `--uninstall` to remove):

    ```bash
    scripts/setup-local-dns.sh            # or: scripts/setup-local-dns.sh myapp.test
    ```

    Otherwise add `127.0.0.1 hzk.test www.hzk.test admin.hzk.test` to `/etc/hosts` (no wildcards there).

4.  **Build and Run Docker Containers**:

    ```bash
    docker-compose up -d --build
    ```

    This will build the images and start the `nginx`, `backend`, `db`, and `frontend` services.

5.  **Install Backend Dependencies & Migrate Database**:

    ```bash
    docker-compose exec backend composer install
    docker-compose exec backend php artisan migrate --seed # --seed to populate initial data
    docker-compose exec backend php artisan storage:link # If you use file uploads
    ```

6.  **Install Frontend Dependencies**:

    ```bash
    docker-compose exec frontend npm install
    ```

7.  **Generate Laravel Application Key**:

    ```bash
    docker-compose exec backend php artisan key:generate
    ```

---

## 🚀 Usage

### Filament Admin Panel:

* Access the admin panel at `http://admin.hzk.test` (redirects to `/admin`).
* Log in with the credentials created by your database seeder (e.g., `php artisan make:filament-user`).
* Navigate to "Pages" to create and manage your content. Remember to set `type` to "Feature" for pages where you want to add "Featured Links".

### Astro Frontend:

* Access the frontend at `http://hzk.test/` (or `http://www.hzk.test/`). <- defaults to the homepage
* Navigate to your pages (e.g., `http://hzk.test/{slug}`). Content updates made in Filament will reflect immediately on page refresh without rebuilding the Astro app.

---

## ☁️ Deployment

See [`docs/aws/`](docs/aws/README.md) for the EC2 + Docker setup, the upgrade runbook, and wildcard domains/TLS.

---

## 🚧 Future Improvements / Considerations

* **More Page Types**: Expand `PageTypesEnum` and create more specialized layouts (e.g., `MediaPageLayout`, `CollectionPageLayout`).
* **Collections**: Create subpages/articles that can be categorised and viewed from a `Collection` page type.
* **Media uploading**: User can upload images, videos or other files to the backend. Using tags/categories you can choose to display for specified pages.
* **Frontend Error Handling**: More robust error pages (e.g., custom 404 page in Astro) when API fetches fail.
* **Deployment Automation**: Set up CI/CD pipelines to automatically rebuild and deploy the Astro frontend whenever content is updated in Filament.
* **WebSSO**: Using Microsoft or Google SSO, authenticate or create new users to the platform.
* **Add support for external integrations** Use this as the centralised platform for your organisation's users.
