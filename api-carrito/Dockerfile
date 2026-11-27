FROM node:22-alpine
RUN apk add --no-cache curl && mkdir -p /data && chown node:node /data
WORKDIR /app
COPY package.json ./
RUN npm install --omit=dev --no-audit --no-fund
COPY index.js .
USER node
EXPOSE 8005
CMD ["node", "index.js"]
