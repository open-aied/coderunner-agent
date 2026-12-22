# CodeRunner Agent

> Open-source, LLM-powered Self-Regulated Learning (SRL) scaffolding for the Moodle CodeRunner plugin.

## Abstract

Large Language Models (LLMs) have created new opportunities for scalable programming
support, but many existing tools prioritize direct coding assistance and remain external
to institutional learning environments. These limitations make it difficult to provide
context-aware feedback, cultivate Self-Regulated Learning (SRL), and give instructors
visibility into how students interact with AI assistance. CodeRunner Agent is an
open-source, LLM-powered SRL scaffolding system integrated with the Moodle
[CodeRunner](https://github.com/trampgeek/moodle-qtype_coderunner) plugin. It combines
an embedded student support panel, SRL-oriented AI scaffolding, automatic SRL phase
detection, code guardrails, and an instructor dashboard for real-time learning analytics.
The student interface supports four operational phases: **Planning**, **Program
Creation**, **Error Correction**, and **Self-Reflection**.

## Architecture

CodeRunner Agent augments a standard Moodle + CodeRunner + Jobe stack with an LLM-backed
Agent API and a student-facing SRL panel.

![Architecture](figures/architecture.png)

## Highlights

- **Embedded student support panel** beside every CodeRunner question.
- **SRL-oriented AI scaffolding** that gives hint-based, context-aware feedback instead of complete solutions.
- **Automatic SRL phase detection** from the student's code and submission state.
- **Code guardrails** that keep responses pedagogical and on-task.
- **Instructor dashboard** for real-time learning analytics across SRL phases.

## Student Agent Panel

The SRL panel appears alongside each CodeRunner question; students pick a phase and
strategy and receive scaffolded LLM feedback on their own code and test results.

![Student Agent Panel](figures/student-interface.png)

## Instructor Dashboard

Instructors get real-time analytics on student interactions: SRL phase distribution,
usage timeline, exercise heatmap, strategy breakdown, satisfaction ratings, and
per-student drill-down.

![Instructor Dashboard](figures/dashboard.png)

## Teaching Console

Teachers and admins start from one navigation page, **CodeRunner Portal** in the top
navigation (`/local/coderunner_agent/console.php`). It has a course switcher, service status
(Jobe, Agent API, LTI) and fixed-size tiles with a few counts and links to Moodle's own pages
for the selected course: questions, quizzes, grades, the Agent panel switch and the connection
to the university Moodle. Admins also get tiles for the site tools and a reversible
**CodeRunner site profile**, which hides the Moodle features a judging site does not use and
makes the console the start page (`CRA_SITE_PROFILE=coderunner` in `.env` applies it on
first start). See [docs/console.md](docs/console.md).

## Quick Start

**Prerequisites:** Docker & Docker Compose, Git, Python 3, and an OpenAI API key.

```bash
# 1. Clone
git clone https://github.com/open-aied/coderunner-agent.git
cd coderunner-agent

# 2. Configure — copy the template and edit it with YOUR values
cp .env.example .env
# Open .env and set your own values. At minimum set OPENAI_API_KEY.
# For any non-localhost use, also set MOODLE_ADMIN_PASSWORD and the MySQL passwords.

# 3. Run
./setup.sh
```

`setup.sh` clones Moodle 4.5 and CodeRunner, applies the agent panel patch, and starts
all containers. After startup (~3-5 min for Moodle initialization):

- **Moodle**: http://localhost (admin / the password you set in `.env`)
- **Agent API**: http://localhost:8001

Then set CodeRunner's Jobe server URL to `http://cra-jobe` via **Site administration >
Plugins > Question types > CodeRunner**.

## Deployment

For a server deployment behind an Apache reverse proxy with SSL:

```bash
cp .env.example .env
# Edit .env: uncomment the PRODUCTION block and set your own domain
# (replace your-domain.example.com) and replace every CHANGE_ME with a strong secret.
./setup.sh --prod
```

Add the reverse-proxy rules from [`deploy/apache-coderunner-agent.conf`](deploy/apache-coderunner-agent.conf)
to your Apache SSL virtual host, then reload Apache.

### Connecting to a school Moodle (LTI 1.3)

Students can open this site from a link in the school's official Moodle and log in
automatically over LTI 1.3. In `.env` (production block), set:

```bash
LTI_ENABLED=true
# The official Moodle (comma-separated if more than one)
LTI_PLATFORM_HOSTS=lms.your-school.example
```

Then run `./setup.sh --prod` (or restart the `moodle` container). On every start the
container enables the LTI authentication and enrolment plugins, forces secure cookies
(`SameSite=None` needs HTTPS), and records which official Moodle may be registered.
It also turns on `allowframembedding` (without it Moodle stops each launch on a "follow the
link below" page instead of opening the course) and sends
`Content-Security-Policy: frame-ancestors 'self'`, so other sites still cannot embed it;
students launch in a new window. Check the
log for `[moodle] LTI enabled`:

```bash
docker logs cra-moodle 2>&1 | grep LTI
```

Each course is registered once, without the official Moodle's site admin: the course
teacher adds a course-level LTI 1.3 tool (public key type "RSA key"). Teachers do this
themselves from their course here: **More → Connect to the university Moodle**
(`/local/coderunner_agent/lti.php`). It publishes the course if needed (students always
land on its course page), shows the values to enter, and checks the
connection; the step-by-step guide for teachers is
[docs/lti-teacher-guide.md](docs/lti-teacher-guide.md) (also in
[Japanese](docs/lti-teacher-guide-ja.md) and [Simplified Chinese](docs/lti-teacher-guide-zh.md)). Admins see every connection under
Site administration → Plugins → Local plugins → LTI connections to the university Moodle. The same steps from the command line:

```bash
scripts/lti-course-tool.sh prepare                  # prints what the teacher enters
scripts/lti-course-tool.sh complete <regid> https://lms.your-school.example <client ID> <deployment ID>
scripts/lti-course-tool.sh list                     # registrations and published id=<uuid>
```

Details are in §8 of [docs/lti-1.3-integration.md](docs/lti-1.3-integration.md). To try
the flow locally first, see [lti-dev/README.md](lti-dev/README.md).

## Network Architecture

```
Browser
  │ HTTPS
  ▼
Apache 2.4 (SSL termination)
  └── /coderunner-agent/*      →  Moodle (PHP/Apache)
                                    │   Docker network
                                    ├── cra-agent  (Agent API, X-CRA-Token)
                                    ├── cra-jobe   (Jobe code sandbox)
                                    └── cra-db     (MySQL)
```

Browsers never call the Agent API. The student panel and the instructor dashboard go
through Moodle (`/local/coderunner_agent/api.php`), which checks the session and sesskey,
fills in the user, course and question itself, and calls the Agent API over the Docker
network with the shared secret `AGENT_SHARED_SECRET` (generated by `setup.sh`). The Agent
API's host port is bound to `127.0.0.1` for local debugging only. Jobe runs on the Docker
network only (`http://cra-jobe` from Moodle). In production, Moodle sits behind an Apache
reverse proxy (default host port `8003`).

## Directory Structure

```
coderunner-agent/
├── agent/                          # FastAPI backend (feedback, analytics, export)
│   ├── main.py                     # App entry point
│   ├── database.py                 # SQLite operations
│   ├── routers/                    # feedback / analytics / export endpoints
│   ├── services/                   # OpenAI integration + SRL prompts, guardrails
│   └── tests/                      # pytest suite
├── coderunner-patch/               # Files injected into CodeRunner (student panel)
│   ├── agent_panel.php             # Panel renderer
│   ├── amd/src/agent_panel.js      # Phase/strategy UI, rating, auto-detect
│   └── styles/agent_panel.css
├── plugins/
│   └── local_coderunner_agent/     # Moodle local plugin (teaching console, dashboard, API proxy, LTI)
├── deploy/                         # Apache reverse-proxy config
├── docs/                           # Teaching console, LTI 1.3 spec, architecture, demo script, teacher guide
├── figures/                        # Architecture & UI figures
├── moodle/                         # Moodle Docker build context
├── docker-compose.yml              # Container orchestration (env-driven)
├── apply_patch.py                  # Deploys the agent panel into CodeRunner
└── setup.sh                        # One-command setup
```

## License

Released under the [GNU General Public License v3.0](LICENSE).

## Acknowledgements

Built on [CodeRunner](https://github.com/trampgeek/moodle-qtype_coderunner),
[Moodle](https://moodle.org/), and [JobeInABox](https://github.com/trampgeek/jobeinabox).
