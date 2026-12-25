<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="assets/readme/chim-title-dark.png">
    <img src="assets/readme/chim-title-light.png" alt="CHIM" height="96">
  </picture>
</p>

<p align="center"><b>AI Framework for Skyrim and Skyrim VR.</b><br>Server and dashboard</p>

## Looking for CHIM?

**Go to the [CHIM repository](https://github.com/Dwemer-Dynamics/CHIM-Legacy).** It has the mod download and the full setup steps.

<p align="center">
  <a href="https://github.com/Dwemer-Dynamics/CHIM-Legacy"><img src="https://img.shields.io/badge/Get%20CHIM-Skyrim%20mod-d98f40?style=for-the-badge" alt="Get CHIM"></a>
</p>

You don't need to download this repository. DwemerDistro installs, updates and runs HerikaServer for you.

## Help

- [Install guide](https://dwemerdynamics.com/chim/installation/) and [FAQ](https://dwemerdynamics.com/chim/faq/)
- Ask in [Discord](https://discord.gg/NDn9qud2ug)

<details>
<summary><b>For developers</b></summary>

Start with [AGENTS.md](AGENTS.md), then [the agent guide](docs/agent-guide.md), [development checks](docs/building.md), or [custom plugins](docs/custom-plugins.md). The client is [CHIM (Legacy)](https://github.com/Dwemer-Dynamics/CHIM-Legacy); this repository owns the server. Keep these guides with installed server files.

Server for the Skyrim mod "CHIM". This component serves as a bridge between the SKSE plugin and various AI providers of text-to-speech, speech-to-text, and AI-based chat generators such as ChatGPT, MeloTTS, koboldcpp, Openrouter, XTTS, etc.

### Data

#### Timestamps
gamets: skyrim internal time. starts at 10'000'000 on save game creation  
localts: unix timestamp of the server
ts: no idea, but I am pretty sure it's coming from Skyrim

### PR Submissions

Building AI systems is complex, and changes can unintentionally affect other connected systems. Before opening a pull request, follow the repository PR template and make sure the change has been discussed with either `RANGROO` or `tyler.maister` in Discord. When adding new features, prefer making them optional or toggleable where practical.

### Biography voice filters

Biography imports and exports accept an optional `tts_filter_preset` column. Choose a trusted preset from the biography editor's Voice Filter list; custom audio filter expressions are not accepted. The preset seeds newly created NPCs only and does not overwrite existing NPC choices. Use `none` to disable filtering explicitly. Older imports without the column preserve saved presets.
Append the column after refid (column 16) in biography CSV files. An explicitly blank value is treated as none.

</details>

## License

See [LICENSE](LICENSE).

CHIM character biographies use material from the "Skyrim: Characters" articles on Unofficial Elder Scrolls Pages and are licensed under the Creative Commons Attribution-Share Alike License.

<p align="center"><a href="https://dwemerdynamics.com"><sub>A Dwemer Dynamics project</sub></a></p>
