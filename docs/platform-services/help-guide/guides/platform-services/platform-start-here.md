---
slug: platform-start-here
title: Start here: Platform Services
module_link: /platform-services
place_link:
content_type: start_here
required_link:
summary: What each Platform Services tile is for and where to find it, and which ones are not finished or not open to an administrator yet.
status: published
roles: Administrator
order: 0
flow:
  - Open the tiles
  - Who may do what
  - Approvals and messages
  - Set up how you work
  - See what needs attention
  - What is not ready
verified: 2026-12-23
verified_commit: hp_erp@f46073244 g2gv0@8f82fcec
---

## Before you start
- Platform Services are tools every module shares. You see only the tiles your role may open.
- Two lists exist and they differ: the grid icon at the top right shows a short list, and the bar behind the arrow beside the bell shows more.
- The bar changes with the screen it is opened on. On the Main Dashboard it lists every tile; on a module's own screen it lists only that module's tiles. This guide opens it on the dashboard: from any other screen, select the first icon in the sidebar, **Main Dashboard**, to get there.
- Where a tile is unfinished, or this guide could not open it as an administrator, the step says so.
- The **Platform services** list shows the status of every tile: **Live**, **In progress** or **Coming soon**. It is behind the link at the top left of a tile's page. That link reads "Platform services" when you opened the tile from the dashboard bar, and the module's name, for example "Organisation", when you opened it from a module's bar.

## Steps
1. At the top right select the grid icon (**Platform services and AI**). The panel lists **Roles and permissions** and **Help guide**, and under **Setup and configuration** it lists **Onboarding**, **Process builder**, **Mobile app rights** and **Releases** (what changed in each version of the product).
   ![The Platform services panel](shots/platform-start-here/01-launcher.png)
2. For the full list, on the dashboard, select the arrow beside the bell (**Toggle platform services**). The bar adds **Workflows**, **Schedules**, **Communication**, **AI Stack**, **Field settings**, **Master setup**, **Knowledge Graph** and **Intelligence**. On a module's own screen the bar is shorter: it shows only what belongs to that module.
   ![The Platform services bar](shots/platform-start-here/02-bar.png)
3. In the grid icon panel, select **Roles and permissions**: it opens the screen where you choose which screens each role can open. **Mobile app rights** in the same panel opens that same screen.
   > This is a screen of Organizational Management, so the bar there (open it with the arrow beside the bell) is that module's shorter bar, without **Master setup**. To get the full bar back, select the first icon in the sidebar, **Main Dashboard**, then open the bar again with the arrow (**Toggle platform services**) if it is closed.
4. In the bar (select **Toggle platform services** again if it has closed), select **Workflows** to decide who signs a request off. It is marked **In progress**.
   ![Workflows](shots/platform-start-here/04-workflows.png)
   > Opened from the dashboard bar, the tabs are **Workflows**, **Approvals**, **Run history**, **Sales automations** and **Sales runs**. Opened from a module's bar, there are only the first three.
   > A notice under the tabs reports the clock that starts scheduled workflows, for example "The clock is running late. Workflows may start a few minutes after their time." If it says the clock is not running, scheduled workflows will not start until the person who looks after the server switches it on.
5. Select **Communication** for every message the platform sends. Its tabs are **Accounts**, **Messages**, **Activity** and **Rules**. The notices at the top say whether messages are really being sent, for example that the delivery clock has stopped or that only test recipients can receive anything from this server.
   ![Communication](shots/platform-start-here/05-communication.png)
6. To set up how you work, select **Onboarding** (the setup steps still to do), **Process builder** (processes that turn into tasks, with three templates) and **Field settings** (extra boxes on forms such as Add employee).
7. Select **Master setup**. It lists, module by module, the policies each module follows. Each policy reads **Not set up** until someone sets it.
   ![Master setup](shots/platform-start-here/07-master-setup.png)
   > For example: **Leave policy** for HRMS; **Probation and notice** and **Hiring stages** for Talent; **Capability scale and scoring** for Capability; **Task priorities and deadlines** for Task management; **Outreach limits**, **Quote and invoice terms** and **Loss reasons** for Sales & Marketing. The row of choices at the top (**HRMS**, **Talent**, **Capability**, **Task management**, **Sales & Marketing**) narrows the list to one module.
8. To see what needs attention across the organisation, start on the dashboard (select the first icon in the sidebar, **Main Dashboard**), open the bar if it is closed, and select **Intelligence**.
   > The Intelligence screen has the same bar. In the bar of a Platform services screen the same place reads **Platform Services Intelligence**: that is a different page, and an administrator only sees "Access restricted" there.
9. Three tiles are not ready for an administrator: **Schedules**, **AI Stack** and **Knowledge Graph**. Open them from the dashboard bar, as in step 8.
   > **Schedules** says "The system jobs could not be loaded" and "Your role does not have access to this screen".
   > **AI Stack** opens **Main Dashboard AI Stack** (from a Platform services screen it only asks you to choose a module). It says "Nothing configured yet", but the server refuses to give an administrator the list of policies and the screen does not say so: do not rely on it.
   > **Knowledge Graph** is marked **In progress** and keeps saying "Loading sync health".
   > The **Platform services** link at the top left of any of these pages opens the list with the status of every tile.

## Expected result
You know which tile to open for which job, and which three to leave alone for now.

## Next
[Find help while you work](general-help)
