# Teacher guide: connecting a judging-site course to the university Moodle

English | [日本語](lti-teacher-guide-ja.md) | [简体中文](lti-teacher-guide-zh.md)

This guide is for teachers. After you connect, students click an activity in their course on the university Moodle and go straight into the course on the code-judging Moodle (called "the judging site" below). They need no separate username or password. Teachers set up the connection themselves. You do not need the university Moodle administrator.

# Part 1: Understanding the judging site

## 1.1 What each site does

| | The judging site | The university Moodle |
|---|---|---|
| What it holds | Programming questions, quizzes, grades, the AI learning assistant | One activity that leads into the judging site |
| Who maintains it | You write questions, open quizzes and check grades in your course on the judging site | You add a tool and an activity to your university course once. After that, you do not need to touch it |

**Connection**: the link between a course on the judging site and a course on the university Moodle. You create it on the judging site. One university course has one connection. If one judging-site course must serve two university courses (for example, two classes), create two connections.

**CodeRunner Portal**: the teachers' start page, in the judging site's top navigation. It shows whether the site's services are working and gathers the links for the selected course: questions, quizzes, grades, the AI learning assistant switch and the connection to the university Moodle.

## 1.2 How students get in

1. A student clicks the activity in the university Moodle course. The browser opens a new window with the home page of this course on the judging site. The student then chooses the quiz to work on.
2. The **first time**, the judging site creates an account for the student and enrols them in the course automatically. No sign-up or password is needed.
3. **After that**, the student always gets the same account, and all their answers are kept under it. Their name, email and student number are updated from the latest information in the university Moodle. Coming in from a different activity or a different connection on the university Moodle also gives the same account.

Student accounts **have no password**. Students can only get in from the activity on the university Moodle. If they open the judging site's address or a bookmark directly, they only see the login page and cannot log in.

In the judging site's gradebook and Agent dashboard, students appear with their name and student number.

## 1.3 How teachers get in

Teachers can log in to the judging site directly, or come in from the activity on the university Moodle. The first time you come in from the university Moodle, the judging site asks whether you already have an account:

- **Choose your existing account and log in (recommended)**: from then on, coming in from the university puts you in your usual teacher account.
- **Create a new account**: you get a new account with the teacher role in this course.

## 1.4 Grades

Students' quiz grades are kept only on the judging site. They are **not written to the university Moodle gradebook**. When you need grades, view or export them in the gradebook of your course on the judging site.

## 1.5 Interface language

The judging site has English, Japanese and Simplified Chinese interfaces. Students who come in from the university Moodle see the language they use on the university Moodle (any other language is shown in English). The AI learning assistant also answers in that language. Anyone can switch it in the user menu at the top right → **Language**.

This guide gives the names used in the English interface of both the judging site and the university Moodle.

# Part 2: Steps

## 2.1 Before you start

- You are a **Teacher** in the course on **the judging site**, and the course already has the quizzes you want students to do.
- You are a teacher in the course on **the university Moodle**.

The easiest way is for one teacher to do both sides in two browser tabs, side by side. It takes about 10 minutes.

## 2.2 Step 1: Create a connection on the judging site

1. Log in to the judging site and go to your course.
2. Open **More → Connect to the university Moodle**.
3. Click **Start a new connection**.

The page opens the wizard for this connection. **Not finished** appears next to the title.

## 2.3 Step 2: Check that the course is published

If the wizard shows a yellow notice "This course is not published as an LTI tool yet", click **Publish the course with the recommended settings** in the notice. If there is no yellow notice, skip this step.

If the notice has no such button, you do not have permission to manage enrolment methods. Contact the judging site administrator.

## 2.4 Step 3: Add the tool in the university Moodle

1. In another tab, open the course on the university Moodle.
2. Open **More → LTI External tools** and click **Add tool**.
3. Fill in each field, following the checklist in **Step 1** of the judging site's wizard. Every row has a **Copy to clipboard** button. Rows marked **change the default** need a value other than the default. These are the easiest to miss:

| Field in the university Moodle | What to enter |
|---|---|
| Tool name | The name in the checklist, `CodeRunner`. You can change it to a name students will understand |
| Tool URL | Copy the value from the checklist |
| LTI version | **LTI 1.3** |
| Public key type | **RSA key** (the default is "Keyset URL"; you must change it) |
| Public key | Copy the whole public key from the checklist, including `-----BEGIN PUBLIC KEY-----` at the start and `-----END PUBLIC KEY-----` at the end |
| Initiate login URL | Copy the value from the checklist |
| Redirection URI(s) | Copy the value from the checklist (the same as Tool URL; do not enter the Initiate login URL) |
| Custom parameters | Copy `id=…` from the checklist |
| Default launch container | **New window** (the judging site cannot be shown inside a university Moodle page) |
| Share launcher's name with tool | **Always** (in the "Privacy" section) |
| Share launcher's email with tool | **Always** |

4. Save.

## 2.5 Step 4: Send the tool back to the judging site

1. In the **LTI External tools** list on the university Moodle, click the edit button of the tool you just saved.
2. Copy the **full address** from the browser's address bar. It ends with `coursetooledit.php?course=…&typeid=…`.
3. Copy the **Client ID** shown on the page.
4. Go back to the judging site's wizard, paste these two values in **Step 2**, and click **Complete the connection**.

When **Connected** appears next to the title, you are done.

## 2.6 Step 5: Add the activity in the university Moodle

1. In the university Moodle course, turn on editing mode, add an activity, and choose the tool you just added. You can give the activity any name, for example "Programming exercises".
2. After saving, click it once yourself to try it: a new window opens with the course home page on the judging site.

One such activity in the university course is enough. If you add several, they all go to the same course home page.

## 2.7 Managing connections

In your course on the judging site, **More → Connect to the university Moodle** shows all connections of this course. Click **⋮ → Edit** to the right of a connection to open it.

| Status | Meaning |
|---|---|
| **Connected** | Working. Students can get in |
| **Not finished** | Step 4 is not done yet. Connections not finished within 30 days are deleted automatically |
| **Key check failed** | Students cannot get in for now. Click **Check again** to retry. If it still fails, contact the judging site administrator |

In the list, **Latest launch** is the last time someone came in from the university. **Users who launched** is the number of people who have come in through this connection.

**Deleting a connection**: click **⋮ → Delete** and confirm. After deletion, students can no longer get in through that tool, but their accounts, enrolments and answers on the judging site are kept. After deleting, also delete the matching tool in **More → LTI External tools** on the university Moodle. Otherwise students who click the activity will see an error.

You do not need to delete connections at the end of a term. Next term, when the university Moodle has a new course, create a new connection for the new course.

# Part 3: When something goes wrong

## 3.1 Problems while connecting

| What you see | What to do |
|---|---|
| The course's More menu has no **Connect to the university Moodle** | You are not a Teacher in this course, or the judging site has not turned on this feature yet. Contact the judging site administrator |
| The top of the page says no university Moodle is configured | Contact the judging site administrator |
| Step 4 says is not an accepted university Moodle | The address you pasted is not from the university Moodle. Make sure you copied the edit page of the tool on the university Moodle |
| Step 4 says The address has no typeid | You copied the address of the "Add tool" page. Save the tool first, then open its **edit** page and copy that address |
| Step 4 says client ID is already registered | This tool is already used in another connection. Open that connection from the connection list, or check whether you copied the wrong tool |
| You entered the wrong Client ID or edit-page address | Enter it again in the wizard and click **Save the connection again** |
| After clicking the activity, the university Moodle shows **Invalid request** | The tool's "Redirection URI(s)" on the university Moodle is wrong. Often the Initiate login URL was entered by mistake. Edit the tool, change it to the value in the checklist (the same as Tool URL), and save |
| After clicking the activity, you see an error about a "public key" or "signature" | "Public key type" was not changed to RSA key, or the public key was not copied in full. Correct it on the university Moodle and save |
| You end up in a different course, or see `missingid` | The tool's "Custom parameters" on the university Moodle do not match `id=…` in the checklist. Correct it and save |
| The activity page is blank, or says the connection was refused | The tool's "Default launch container" is not New window, or the activity has its own different display setting. Change it to New window |

For all the problems above that you fix on the university Moodle, you do not need to redo the connection on the judging site.

## 3.2 Common student problems

You can pass the "What to do" column of this table straight to students.

| What the student sees | Cause | What to do |
|---|---|---|
| Clicking the activity does not open a new window | The browser blocked the pop-up window | Click the "Open in new window" link on the university Moodle page, or allow the university Moodle to open pop-up windows in the browser |
| The judging site shows a login page asking for a username and password | The account has no password and cannot log in on the login page. Usually the student opened the judging site's address or a bookmark directly, or the login expired after a long time without activity | Close this window, go back to the university Moodle and click the activity again |
| The student closed the window in the middle of a quiz, or the login expired | Answers are saved in the student's account on the judging site | Come in again from the activity on the university Moodle and open the same quiz to continue. Answers where the student clicked **Check** or moved to another page are saved. Input not yet submitted may be lost. For timed quizzes, the timer **does not pause** while the window is closed |
| The student had their own account on the judging site before and now cannot see their earlier answers | Coming in from the university uses a different account. The earlier answers stay under the old account | Contact the teacher. The teacher can still see the old account's answers on the judging site |
| After coming in, the student is told the quiz cannot be attempted yet, or is already closed | The quiz's open time, close time or other settings on the judging site | Contact the teacher |
| The university gradebook has no quiz scores | Grades are kept only on the judging site | Check your grades on the quiz page on the judging site |
| The interface language is wrong | The judging site follows the university Moodle's language | Switch it in the user menu at the top right of the judging site → **Language** |
| The AI learning assistant says "Too many requests. Wait a minute and try again." | Too many questions in a short time | Wait a minute and try again |
| The AI learning assistant says "Your session has expired. Reload the page and try again." | The page has been open too long | Reload the page. If it still appears, go back to the university Moodle and click the activity again |
| On a shared computer, the next person saw my account | The login was still active in the browser | When you finish, click **Log out** in the user menu at the top right of the judging site, or close the whole browser |
