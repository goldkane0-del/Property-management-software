FROM node:26-trixie-slim
RUN npm install --global pnpm@10.28.0
WORKDIR /repo
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml ./
COPY apps/web/package.json apps/web/
COPY packages/api-types/package.json packages/api-types/
RUN pnpm install --frozen-lockfile
COPY apps/web apps/web
COPY packages packages
WORKDIR /repo/apps/web
CMD ["pnpm", "dev"]
