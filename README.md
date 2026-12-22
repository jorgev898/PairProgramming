# PairSync

Web platform for remote pair programming with an AI tutor, built for teaching Kotlin and Android development. Two students share a room as **driver** and **navigator**, write code together and ask the tutor for help, while teachers manage courses and grades.

## Features

- **Pair rooms:** join with a 6-character code, swap roles, see your partner's cursor and chat
- **Shared editor:** Monaco editor, with the navigator in read-only mode
- **Code execution:** Kotlin, Python, Java and JavaScript, plus a preview for Jetpack Compose code
- **AI tutor:** a LangGraph agent with streamed replies; both students share the same conversation
- **Courses:** lessons, challenges, video content and student enrollment
- **Grading:** teachers grade students and can sync the results to Moodle
- **Languages:** English and Spanish

## Tech stack

PHP 8.2+, Laravel 12, Blade, Tailwind CSS 4, Vite, Monaco Editor, LangGraph, MySQL or SQLite, Docker

## Run locally

Requires PHP 8.2+, Composer and Node.js 20.19+.

```bash
git clone https://github.com/jorgev898/PairProgramming.git
cd PairProgramming
composer install
npm install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm run build
php artisan serve
```

Open http://localhost:8000 and create an account.

To load the sample MVVM course:

```bash
php artisan db:seed --class=MvvmCourseSeeder
```

### Optional services

| Variables | Used for |
| --- | --- |
| `LANGRAPH_API_URL`, `LANGRAPH_API_KEY`, `LANGRAPH_AGENT_ID` | AI tutor |
| `MOODLE_URL`, `MOODLE_WS_TOKEN`, `MOODLE_COURSE_ID` | Grade sync with Moodle |

The browser never receives these values. Requests to the AI tutor go through `AgentController`, which only accepts messages from the two people in the room.

## Tests

```bash
php artisan test
```

## Authors

Built by [Jorge Vergel](https://github.com/jorgev898) and cperez233.
