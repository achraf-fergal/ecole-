# Ecole — Learning Management Platform

A full-stack learning platform built to support digital education workflows, from course delivery to assessment and administration.

This repository contains a Laravel API/backend and a separate Next.js frontend. The project is developed as an evolving application; the sections below describe the architecture and capabilities represented in the codebase, not a claim of production certification.

## Project highlights

- **Learning experience:** course-oriented learning workflows and student-facing interfaces.
- **Assessment workflows:** exercise authoring and assessment-related functionality, supported by dedicated frontend tests.
- **Administration:** interfaces and backend services for managing learning content and platform operations.
- **Multi-tenant foundation:** application structure designed to support distinct education entities and their data boundaries.
- **API-driven architecture:** a Laravel backend serving a modern Next.js application.

## Technology stack

| Layer | Technologies |
| --- | --- |
| Backend | PHP 8.3+, Laravel 13, Laravel Sanctum, Socialite, JWT Auth |
| Frontend | Next.js 16, React 19, TypeScript |
| UI | Tailwind CSS 4 |
| Testing | PHPUnit, Node.js test runner, Playwright-based acceptance tests |

## Repository structure

```text
.
├── backend/     # Laravel application, API, domain services and backend tests
└── frontend/    # Next.js application, UI components and frontend tests
```

## Development and testing

### Backend

From the `backend/` directory:

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan test
```

Configure the database and any required service credentials in the local `.env` file before running migrations.

### Frontend

From the `frontend/` directory:

```bash
npm install
npm run dev
```

Available project checks:

```bash
npm run lint
npm run build
npm run test:editor
npm run test:assessment
npm run test:acceptance
```

The frontend requires a compatible Node.js version and the backend API configuration used by the local environment.

## Engineering focus

This project demonstrates practical full-stack engineering across API design, frontend application architecture, learning-domain workflows, administration interfaces, and automated testing.

## Project status

Actively evolving. Features, deployment configuration, and integrations may change as development continues. For implementation details, inspect the backend and frontend source directories.

---

Built by [Achraf Fergal](https://github.com/achraf-fergal).
